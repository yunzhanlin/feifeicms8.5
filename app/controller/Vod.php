<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\model\Media;
use app\service\MediaUrlGuard;
use app\service\LegacyUrlGenerator;
use app\service\FrontendData;
use app\service\CsrfToken;
use app\service\SiteSettings;
use app\service\MediaAccess;
use app\service\PlaybackPosition;
use app\service\PlaybackPlayerRegistry;
use think\exception\HttpException;
use think\facade\Db;
use think\response\Redirect;
use think\response\View;

require_once dirname(__DIR__) . '/service/CommentPresentation.php';

final class Vod extends BaseController
{
    public function __construct(
        \think\App $app,
        private readonly MediaUrlGuard $mediaUrlGuard,
        private readonly FrontendData $frontend,
        private readonly CsrfToken $csrf,
        private readonly SiteSettings $settings,
        private readonly MediaAccess $mediaAccess,
    ) {
        parent::__construct($app);
    }

    public function detail(int $id): View
    {
        $media = $this->findPublished($id);
        $mediaData = $media->toArray();
        $legacyVod = $this->frontend->vod($mediaData);
        $playerNames = PlaybackPlayerRegistry::enabledNames();
        $players = array_keys($playerNames);
        $sources = $this->frontend->sources($this->sources($media, $players), $playerNames);
        $orderedSources = $this->frontend->orderedSources($sources, $players);
        $defaultPlayUrl = '';
        foreach ($orderedSources as $source) {
            if ($source['episodes'] === []) continue;
            $defaultPlayUrl = ff_play_url($id, $source['play_index'], 0);
            break;
        }
        $related = Db::table('ffx_media')->where('status', 'published')->whereNull('deleted_at')->where('category_id', (int) $media->category_id)
            ->where('id', '<>', $id)->order('view_count', 'desc')->order('id', 'desc')->limit($this->settings->int('admin.content.related_limit', 12, 0, 50))->select()->toArray();
        $comments = Db::table('ffx_comments')->where('target_type', 'media')->where('target_id', $id)->where('status', 'approved')->whereNull('deleted_at')->whereNull('parent_id')->order('created_at', 'desc')->limit(20)->select()->toArray();
        $scenarios = Db::table('ffx_scenarios')->where('media_id', $id)->where('status', 'published')->whereNull('deleted_at')->order('sort_order')->order('episode_no')->limit(6)->select()->toArray();
        $access = $this->mediaAccess->status($mediaData, \app\service\UserSession::id());
        $assets = array_values(array_filter(
            Db::table('ffx_media_assets')->where('media_id', $id)->order('asset_type')->order('sort_order')->order('id')->select()->toArray(),
            fn (array $asset): bool => $this->mediaUrlGuard->allow((string) ($asset['url'] ?? '')) !== null
                && (($asset['asset_type'] ?? '') !== 'download' || $access['allowed']),
        ));
        $userId = \app\service\UserSession::id();
        $userScore = $userId > 0 ? Db::table('ffx_ratings')->where('user_id', $userId)->where('target_type', 'media')->where('target_id', $id)->value('score') : null;
        $actors = array_values(array_filter(array_map('trim', preg_split('/[,\/、|]+/u', (string) ($legacyVod['vod_actor'] ?? '')) ?: [])));
        $sameActorItems = [];
        if ($actors !== []) {
            $sameActorItems = Db::table('ffx_media')->where('status', 'published')->whereNull('deleted_at')->where('id', '<>', $id)
                ->whereLike('metadata', '%' . $actors[0] . '%')->order('view_count', 'desc')->limit(12)->select()->toArray();
        }
        return view(ff_theme_view('vod/detail'), $this->frontend->shared($media->title . ' - ' . $this->settings->string('admin.base.site_name', (string) config('feifei.site_name'))) + [
            'media' => $mediaData,
            'vod' => $legacyVod,
            'sources' => $sources, 'orderedSources' => $orderedSources, 'defaultPlayUrl' => $defaultPlayUrl,
            'tags' => Db::table('ffx_media_tags')->alias('mt')->join(['ffx_tags' => 't'], 't.id = mt.tag_id')->where('mt.media_id', $id)->order('t.name')->field('t.*')->select()->toArray(),
            'credits' => $this->credits($id),
            'rating' => ['score' => number_format((float) ($media->rating ?? 0), 1), 'count' => (int) ($media->rating_count ?? 0), 'user_score' => $userScore],
            'sameActors' => $actors, 'sameActorLabel' => $actors[0] ?? '', 'sameActorActive' => $actors[0] ?? '', 'sameActorItems' => $this->frontend->vodList($sameActorItems),
            'scenarios' => $scenarios, 'scenarioCount' => Db::table('ffx_scenarios')->where('media_id', $id)->where('status', 'published')->whereNull('deleted_at')->count(),
            'assets' => $assets,
            'commentCount' => count($comments), 'commentHtml' => $this->commentHtml($comments),
            'commentLoginRequired' => $this->settings->bool('admin.comments.guest_enabled', true) ? 0 : 1,
            'commentsEnabled' => $this->settings->bool('admin.comments.user_forum', true) ? 1 : 0,
            'isLoggedIn' => \app\service\UserSession::id() > 0 ? 1 : 0,
            'csrf' => $this->csrf->get(),
            'related' => $this->frontend->vodList($related),
            'access' => $access,
            'accessMessage' => mb_substr(trim((string) $this->request->get('access_message', $access['message'])), 0, 200),
        ]);
    }

    public function play(int $id, int $sid, int $pid): View|Redirect
    {
        $sourceIndex = PlaybackPosition::internalSourceIndex($sid);
        $episodeIndex = PlaybackPosition::internalEpisodeIndex($pid);
        if ($sourceIndex === null || $episodeIndex === null) {
            return redirect(ff_play_url($id, max(0, $sid - 1), max(0, $pid - 1)), 301);
        }
        $media = $this->findPublished($id);
        $access = $this->mediaAccess->status($media->toArray(), \app\service\UserSession::id());
        if (!$access['allowed']) throw new HttpException(403, $access['message']);
        $playerNames = PlaybackPlayerRegistry::enabledNames();
        $players = array_keys($playerNames);
        $sourceRows = $this->frontend->sources($this->sources($media, $players), $playerNames);
        $source = $sourceRows[$sourceIndex] ?? null;
        $episode = is_array($source) ? ($source['episodes'][$episodeIndex] ?? null) : null;
        if (!is_array($source) || !is_array($episode)) {
            throw new HttpException(404, '播放线路或剧集不存在');
        }
        $legacyVod = $this->frontend->vod($media->toArray());
        $related = Db::table('ffx_media')->where('status', 'published')->whereNull('deleted_at')->where('category_id', (int) $media->category_id)
            ->where('id', '<>', $id)->order('view_count', 'desc')->order('id', 'desc')->limit($this->settings->int('admin.content.related_limit', 12, 0, 50))->select()->toArray();
        $currentUrl = (string) $episode['url'];
        try {
            $plan = $this->app->make(\app\service\PlayerResolver::class)->plan((string) $source['code']);
        } catch (\RuntimeException) {
            // Show parser configuration errors in the player, not as a page-wide 500.
            $plan = ['endpoint' => '', 'mode' => 'json', 'force' => true];
        }
        if ($plan['endpoint'] !== '' && $plan['mode'] === 'iframe') {
            $this->request->withMiddleware(['feifei_frame_origin' => \app\service\PlayerResolver::origin($plan['endpoint'])]);
        }
        return view(ff_theme_view('vod/play'), $this->frontend->shared($media->title . ' ' . $episode['title']) + [
            'media' => $media->toArray(), 'vod' => $legacyVod,
            'source' => $source, 'episode' => $episode,
            'sources' => $sourceRows, 'orderedSources' => $this->frontend->orderedSources($sourceRows, $players),
            'currentSource' => $source,
            'current' => ['title' => $episode['title'], 'url' => $currentUrl],
            'mediaUrl' => $currentUrl, 'sid' => $sourceIndex, 'pid' => $episodeIndex,
            'playerForceParser' => $plan['force'] ? 1 : 0,
            'prevUrl' => $episodeIndex > 0 ? ff_play_url($id, $sourceIndex, $episodeIndex - 1) : '',
            'nextUrl' => isset($source['episodes'][$episodeIndex + 1]) ? ff_play_url($id, $sourceIndex, $episodeIndex + 1) : '',
            'playerAutoplay' => $this->settings->bool('admin.player.play_autoplay') ? 1 : 0,
            'playerAutoNext' => $this->settings->bool('admin.player.play_auto_next', true) ? 1 : 0,
            'danmakuEnabled' => $this->settings->bool('admin.player.danmaku_enabled', true) ? 1 : 0,
            'danmuVideoId' => 'vod-' . $id . '-' . $sourceIndex . '-' . $episodeIndex,
            'related' => $this->frontend->vodList($related),
            'csrf' => $this->csrf->get(),
        ]);
    }

    public function scenarios(int $id): View
    {
        $media = $this->findPublished($id);
        $rows = Db::table('ffx_scenarios')->where('media_id', $id)->where('status', 'published')->whereNull('deleted_at')
            ->order('sort_order')->order('episode_no')->order('id')->select()->toArray();
        return view(ff_theme_view('vod/scenarios'), $this->frontend->shared($media->title . ' 分集剧情') + [
            'vod' => $this->frontend->vod($media->toArray()), 'scenarios' => $rows, 'pageActive' => '',
        ]);
    }

    public function scenario(int $id): View
    {
        $scenario = Db::table('ffx_scenarios')->where('id', $id)->where('status', 'published')->whereNull('deleted_at')->find();
        if ($scenario === null) throw new HttpException(404, '剧情不存在或未发布');
        $media = $this->findPublished((int) $scenario['media_id']);
        $base = Db::table('ffx_scenarios')->where('media_id', (int) $scenario['media_id'])->where('status', 'published')->whereNull('deleted_at');
        $previous = (clone $base)->where('episode_no', '<', (int) $scenario['episode_no'])->order('episode_no', 'desc')->find();
        $next = (clone $base)->where('episode_no', '>', (int) $scenario['episode_no'])->order('episode_no')->find();
        return view(ff_theme_view('vod/scenario'), $this->frontend->shared($media->title . ' ' . ($scenario['title'] ?: '第' . $scenario['episode_no'] . '集剧情')) + [
            'vod' => $this->frontend->vod($media->toArray()), 'scenario' => $scenario, 'previous' => $previous, 'next' => $next, 'pageActive' => '',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function credits(int $mediaId): array
    {
        $rows = Db::table('ffx_media_people')->alias('mp')->join(['ffx_people' => 'p'], 'p.id = mp.person_id')
            ->where('mp.media_id', $mediaId)->where('p.status', 'published')->whereNull('p.deleted_at')
            ->order('mp.sort_order')->order('p.id')
            ->field('p.id,p.kind,p.name,p.avatar_url,mp.credit_type,mp.character_name')->select()->toArray();

        $actors = $roles = [];
        foreach ($rows as $index => $row) {
            LegacyUrlGenerator::prime('ffx_people', $row);
            $name = mb_strtolower(trim($row['name']));
            $counterpart = mb_strtolower(trim($row['character_name']));
            if ($name === '' || $counterpart === '') continue;
            if ($row['credit_type'] === 'actor' && $row['kind'] === 'person') {
                $actors[$name][$counterpart][] = $index;
            } elseif (in_array($row['credit_type'], ['character', 'role'], true)
                && in_array($row['kind'], ['character', 'role'], true)) {
                $roles[$counterpart][$name][] = $index;
            }
        }

        foreach ($actors as $actor => $characters) {
            foreach ($characters as $character => $actorRows) {
                $roleRows = $roles[$actor][$character] ?? [];
                foreach ($actorRows as $index) {
                    $rows[$index]['credit_type'] = '饰 ' . trim($rows[$index]['character_name']);
                    $rows[$index]['character_name'] = '';
                }
                // Merge a reciprocal pair only when both people are unambiguous.
                if (count($actorRows) !== 1 || count($roleRows) !== 1) continue;
                $actorIndex = $actorRows[0];
                $roleIndex = $roleRows[0];
                $rows[$actorIndex]['avatar_url'] = $rows[$actorIndex]['avatar_url'] ?: $rows[$roleIndex]['avatar_url'];
                unset($rows[$roleIndex]);
            }
        }

        return array_map($this->frontend->imageFields(...), array_values($rows));
    }

    private function findPublished(int $id): Media
    {
        $media = Media::where('id', $id)->where('status', 'published')->whereNull('deleted_at')->find();
        if ($media === null) {
            throw new HttpException(404, '影片不存在或未发布');
        }
        return $media;
    }

    /** @param list<string> $players @return list<array<string, mixed>> */
    private function sources(Media $media, array $players): array
    {
        $result = [];
        $sources = Db::table('ffx_play_sources')->where('media_id', (int) $media->id)->where('status', 'enabled')->order('sort_order')->order('id')->select()->toArray();
        $sources = PlaybackPlayerRegistry::filterSources($sources, $players);
        foreach ($sources as $source) {
            $row = $source;
            $row['episodes'] = Db::table('ffx_episodes')->where('media_id', (int) $media->id)->where('source_id', (int) $source['id'])
                ->where('status', 'enabled')->order('sort_order')->order('id')->select()->toArray();
            $result[] = $row;
        }
        return $result;
    }

    /** @param array<int, array<string, mixed>> $comments */
    private function commentHtml(array $comments): string
    {
        if ($comments === []) return '<p class="empty-note">暂无评论</p>';
        $html = '';
        $replyGroups = \app\service\CommentReplies::recent(array_column($comments, 'id'), 20, 'media');
        foreach ($comments as $comment) {
            $html .= \app\service\CommentPresentation::html($comment);
            $replies = $replyGroups[(int) $comment['id']] ?? [];
            foreach ($replies as $reply) {
                $html .= \app\service\CommentPresentation::html($reply,true);
            }
        }
        return $html;
    }
}
