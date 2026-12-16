<?php
declare(strict_types=1);

namespace app\controller\admin;

use app\BaseController;
use app\service\AuditLogger;
use app\service\CollectionRunner;
use app\service\CollectionCategoryMap;
use app\service\CsrfToken;
use app\service\SiteSettings;
use think\exception\HttpException;
use think\facade\Db;
use think\Response;
use Throwable;

final class Collections extends BaseController
{
    public function __construct(\think\App $app, private readonly CsrfToken $csrf, private readonly AuditLogger $audit, private readonly CollectionRunner $runner, private readonly CollectionCategoryMap $categoryMap, private readonly SiteSettings $settings)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $resourceType = $this->resourceType((string) $this->request->get('type', 'video'));
        $trash = (int) $this->request->get('deleted', 0) === 1;
        return view('/admin/collections/index', [
            'sources' => Db::table('ffx_collection_sources')->where('resource_type', $resourceType)
                ->where('status', $trash ? '=' : '<>', 'deleted')->order('id', 'desc')->select()->toArray(),
            'resumeJob' => Db::table('ffx_collection_jobs')->whereIn('state', ['queued', 'running'])->order('id', 'desc')->find(),
            'resourceType' => $resourceType,
            'resourceLabel' => $resourceType === 'scenario' ? '剧情' : '视频',
            'trash' => $trash,
            'csrf' => $this->csrf->get(),
        ]);
    }

    public function jobs(): Response
    {
        return view('/admin/collections/jobs', [
            'jobs' => Db::table('ffx_collection_jobs')->alias('j')->leftJoin(['ffx_collection_sources' => 's'], 's.id = j.source_id')
                ->field('j.*,s.name as source_name')->order('j.id', 'desc')->limit(100)->select()->toArray(),
            'csrf' => $this->csrf->get(),
        ]);
    }

    public function progress(int $jobId): Response
    {
        $job = $this->progressJob($jobId);
        $status = $this->progressData($job);
        if ($this->request->get('status') === '1') {
            return json($status)->header(['Cache-Control' => 'no-store']);
        }
        return view('/admin/collections/progress', [
            'job' => $job, 'status' => $status, 'csrf' => $this->csrf->get(),
            'delay' => $this->settings->int('admin.collection.collect_time', 0, 0, 5) * 1000,
            'autoRun' => $this->request->get('run') === '1',
        ]);
    }

    public function create(): Response
    {
        return $this->form(null, $this->resourceType((string) $this->request->get('type', 'video')));
    }

    public function edit(int $id): Response
    {
        $item = $this->requireSource($id);
        return $this->form($item, $this->resourceType((string) ($item['resource_type'] ?? 'video')));
    }

    public function resource(int $id): Response
    {
        $source = $this->requireSource($id);
        if (($source['resource_type'] ?? 'video') === 'scenario') {
            return redirect('/admin/vod-tools/scenario-collect?source_id=' . $id);
        }
        $filters = [
            'page' => max(1, (int) $this->request->get('pg', 1)),
            't' => max(0, (int) $this->request->get('t', 0)),
            'h' => max(0, min(8760, (int) $this->request->get('h', 0))),
            'wd' => mb_substr(trim((string) $this->request->get('wd', '')), 0, 100),
        ];
        $error = '';
        $upstream = ['page' => 1, 'pagecount' => 1, 'limit' => 20, 'total' => 0, 'categories' => [], 'items' => [], 'protocol' => (string) $source['source_type']];
        try {
            $upstream = $this->runner->browse($source, $filters);
        } catch (Throwable $exception) {
            $error = mb_substr($exception->getMessage(), 0, 1000);
        }
        $mapping = json_decode((string) ($source['category_mapping'] ?? '{}'), true);
        $mapping = is_array($mapping) ? $mapping : [];
        $categories = $this->localCategories();
        $mapping = $this->categoryMap->normalize($mapping, array_map('intval', array_column($categories, 'id')));
        $paginationStart = max(1, min((int) $upstream['page'] - 2, (int) $upstream['pagecount'] - 4));
        return view('/admin/collections/resource', [
            'source' => $source,
            'upstream' => $upstream,
            'mapping' => $mapping,
            'suggestions' => $this->suggestMapping($upstream['categories'], $categories),
            'categoryNames' => array_column($categories, 'name', 'id'),
            'categories' => $categories,
            'filters' => $filters,
            'paginationPages' => range($paginationStart, min((int) $upstream['pagecount'], $paginationStart + 4)),
            'error' => $error,
            'csrf' => $this->csrf->get(),
        ]);
    }

    public function store(): Response
    {
        $this->csrf->requirePost($this->request);
        $data = $this->payload();
        if (Db::table('ffx_collection_sources')->where('resource_type', $data['resource_type'])->where('endpoint', $data['endpoint'])->count() > 0) {
            throw new HttpException(422, '该资源库地址已存在；如已删除，请先在资源库回收站恢复后编辑');
        }
        $data['created_at'] = gmdate('Y-m-d H:i:s');
        $data['updated_at'] = $data['created_at'];
        $id = Db::table('ffx_collection_sources')->insertGetId($data);
        $this->audit->record('collection_source.create', 'collection_source', $id, null, $data);
        return redirect('/admin/collections/' . $id . '/edit');
    }

    public function update(int $id): Response
    {
        $this->csrf->requirePost($this->request);
        $data = $this->payload();
        $data['updated_at'] = gmdate('Y-m-d H:i:s');
        $before = Db::transaction(function () use ($id, &$data): array {
            $before = $this->requireSource($id, true);
            $data['category_mapping'] = (string) ($before['category_mapping'] ?? '{}');
            Db::table('ffx_collection_sources')->where('id', $id)->update($data);
            return $before;
        });
        $this->audit->record('collection_source.update', 'collection_source', $id, $before, $data);
        return redirect('/admin/collections/' . $id . '/edit');
    }

    public function delete(int $id): Response
    {
        $this->csrf->requirePost($this->request);
        $before = Db::transaction(function () use ($id): array {
            // Workers and schedulers take this parent lock before claiming work.
            $source = Db::table('ffx_collection_sources')->where('id', $id)->lock(true)->find();
            if ($source === null) throw new HttpException(404, '采集源不存在');
            if (Db::table('ffx_collection_jobs')->where('source_id', $id)->where('state', 'running')->count() > 0) {
                throw new HttpException(409, '该资源库正在采集，请等待当前任务结束后再删除');
            }
            $now = gmdate('Y-m-d H:i:s');
            Db::table('ffx_collection_sources')->where('id', $id)->update(['status' => 'deleted', 'updated_at' => $now]);
            Db::table('ffx_collection_jobs')->where('source_id', $id)->where('state', 'queued')
                ->update(['state' => 'cancelled', 'error_message' => '资源库已删除，待执行任务已取消', 'finished_at' => $now]);
            Db::table('ffx_cron_tasks')->where('source_id', $id)->update(['status' => 'disabled', 'updated_at' => $now]);
            return $source;
        });
        $this->audit->record('collection_source.delete', 'collection_source', $id, $before, ['status' => 'deleted']);
        return redirect('/admin/collections?type=' . $this->resourceType((string) $before['resource_type']));
    }

    public function restore(int $id): Response
    {
        $this->csrf->requirePost($this->request);
        $before = Db::transaction(function () use ($id): array {
            $source = Db::table('ffx_collection_sources')->where('id', $id)->lock(true)->find();
            if ($source === null) throw new HttpException(404, '采集源不存在');
            if ($source['status'] === 'deleted') Db::table('ffx_collection_sources')->where('id', $id)
                ->update(['status' => 'disabled', 'updated_at' => gmdate('Y-m-d H:i:s')]);
            return $source;
        });
        $this->audit->record('collection_source.restore', 'collection_source', $id, $before,
            ['status' => $before['status'] === 'deleted' ? 'disabled' : $before['status']]);
        // Restoration does not restart cancelled jobs or enable old schedules.
        return redirect('/admin/collections/' . $id . '/edit');
    }

    public function mapping(int $id): Response
    {
        $this->csrf->requirePost($this->request);
        $posted = (array) $this->request->post('mapping', []);
        $validLocalIds = array_map('intval', array_column($this->localCategories(), 'id'));
        $mapping = $this->categoryMap->normalize($posted, $validLocalIds);
        [$before, $encoded] = Db::transaction(function () use ($id, $mapping, $validLocalIds): array {
            $before = Db::table('ffx_collection_sources')->where('id', $id)->lock(true)->find();
            if ($before === null || $before['status'] === 'deleted') throw new HttpException(404, '采集源不存在或已删除');
            if ((string) $this->request->post('partial', '') === '1') {
                $existing = json_decode((string) ($before['category_mapping'] ?? '{}'), true);
                $existing = is_array($existing) ? $this->categoryMap->normalize($existing, $validLocalIds) : [];
                $mapping = array_replace($existing, $mapping);
            }
            $encoded = json_encode((object) $mapping, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            Db::table('ffx_collection_sources')->where('id', $id)->update(['category_mapping' => $encoded, 'updated_at' => gmdate('Y-m-d H:i:s')]);
            return [$before, $encoded];
        });
        $this->audit->record('collection_source.mapping', 'collection_source', $id, $before, ['category_mapping' => $encoded]);
        return redirect('/admin/collections/' . $id . '/resource');
    }

    public function queue(int $id): Response
    {
        $this->csrf->requirePost($this->request);
        $this->requireSource($id);
        $page = max(1, (int) $this->request->post('page', 1));
        $limit = min(100, max(1, (int) $this->request->post('limit', $this->settings->int('admin.collection.batch_size', 50, 1, 100))));
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) $this->request->post('ids', []))))), 0, 100);
        $hours = max(0, min(8760, (int) $this->request->post('h', 0)));
        $typeId = max(0, (int) $this->request->post('t', 0));
        $keyword = mb_substr(trim((string) $this->request->post('wd', '')), 0, 100);
        $player = mb_substr(trim((string) $this->request->post('play', '')), 0, 80);
        $scope = (string) $this->request->post('scope', $ids !== [] ? 'selected' : 'page');
        if (!in_array($scope, ['selected', 'page', 'all'], true)) $scope = 'page';
        if ($scope === 'selected' && $ids === []) throw new HttpException(422, '请先勾选要采集的资源');
        $cursor = ['page' => $page, 'limit' => $limit];
        if ($scope === 'selected' && $ids !== []) $cursor['ids'] = implode(',', $ids);
        if ($scope === 'all') {
            $cursor['page'] = 1;
            $cursor['page_end'] = max(1, min(100000, (int) $this->request->post('pagecount', 100000)));
            $cursor['max_pages_per_run'] = 5;
        }
        if ($hours > 0) $cursor['h'] = $hours;
        if ($typeId > 0) $cursor['t'] = $typeId;
        if ($keyword !== '') $cursor['wd'] = $keyword;
        if ($player !== '') $cursor['play'] = $player;
        $mode = $scope === 'all' ? match ($hours) { 24 => 'today', 168 => 'week', default => 'full' } : 'manual';
        $jobId = Db::transaction(function () use ($id, $mode, $cursor): int {
            $this->requireSource($id, true);
            return (int) Db::table('ffx_collection_jobs')->insertGetId([
                'source_id' => $id, 'idempotency_key' => 'manual-' . $id . '-' . bin2hex(random_bytes(10)),
                'mode' => $mode, 'state' => 'queued',
                'cursor_value' => json_encode($cursor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        });
        $this->audit->record('collection_job.queue', 'collection_job', $jobId, null, ['source_id' => $id] + $cursor);
        if ((int) $this->request->post('progress', 0) === 1) {
            return redirect('/admin/collections/jobs/' . $jobId . ((int) $this->request->post('execute_now', 1) === 1 ? '?run=1' : ''));
        }
        if ((int) $this->request->post('execute_now', 1) === 1) {
            try {
                $result = $this->runner->run((int) $jobId);
                $this->audit->record('collection_job.execute', 'collection_job', $jobId, null, $result);
            } catch (Throwable $exception) {
                $this->request->withMiddleware(['submissionError' => '采集失败，请查看任务记录']);
                Db::table('ffx_collection_jobs')->where('id', $jobId)->where('state', 'queued')->update([
                    'state' => 'failed', 'error_count' => 1,
                    'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                ]);
                $this->audit->record('collection_job.fail', 'collection_job', $jobId, null, ['error' => $exception->getMessage()]);
            }
        }
        return redirect($scope === 'all' ? '/admin/collections#collection-jobs' : '/admin/collections/' . $id . '/resource?pg=' . $page);
    }

    public function execute(int $jobId): Response
    {
        $this->csrf->requirePost($this->request);
        $progress = (int) $this->request->post('progress', 0) === 1;
        $expectedPage = $progress ? max(1, (int) $this->request->post('page', 1)) : null;
        // Finish recording the current page even if the browser closes it.
        if ($progress) ignore_user_abort(true);
        $interrupted = false;
        try {
            $result = $this->runner->run($jobId, $expectedPage);
            $this->audit->record('collection_job.execute', 'collection_job', $jobId, null, $result);
        } catch (Throwable $exception) {
            $interrupted = true;
            $this->request->withMiddleware(['submissionError' => '采集失败，请查看任务记录']);
            $this->audit->record('collection_job.fail', 'collection_job', $jobId, null, ['error' => $exception->getMessage()]);
        }
        if ($progress && $this->request->isAjax()) {
            return json($this->progressData($this->progressJob($jobId)) + ['interrupted' => $interrupted])
                ->header(['Cache-Control' => 'no-store']);
        }
        if ($progress) return redirect('/admin/collections/jobs/' . $jobId);
        return redirect('/admin/collections');
    }

    public function retry(int $jobId): Response
    {
        $this->csrf->requirePost($this->request);
        $job = Db::table('ffx_collection_jobs')->where('id', $jobId)->find();
        if ($job === null) {
            throw new HttpException(404, '任务不存在');
        }
        $job = Db::transaction(function () use ($jobId, $job): array {
            $this->requireSource((int) $job['source_id'], true);
            $job = Db::table('ffx_collection_jobs')->where('id', $jobId)->lock(true)->find();
            if ($job === null || !in_array((string) $job['state'], ['failed', 'completed_with_errors', 'completed'], true)) {
                throw new HttpException(409, '只能重试已结束的采集任务');
            }
            $changed = Db::table('ffx_collection_jobs')->where('id', $jobId)->where('state', (string) $job['state'])
                ->update(['state' => 'queued', 'error_message' => null, 'started_at' => null, 'finished_at' => null]);
            if ($changed !== 1) throw new HttpException(409, '采集任务状态已变化，请刷新后重试');
            return $job;
        });
        $this->audit->record('collection_job.retry', 'collection_job', $jobId, $job, ['state' => 'queued']);
        if ((int) $this->request->post('progress', 0) === 1) return redirect('/admin/collections/jobs/' . $jobId . '?run=1');
        return redirect('/admin/collections');
    }

    private function progressJob(int $jobId): array
    {
        $job = Db::table('ffx_collection_jobs')->alias('j')->leftJoin(['ffx_collection_sources' => 's'], 's.id = j.source_id')
            ->field('j.*,s.name as source_name,s.resource_type')->where('j.id', $jobId)->find();
        if ($job === null) throw new HttpException(404, '采集任务不存在');
        return $job;
    }

    private function progressData(array $job): array
    {
        $cursor = json_decode((string) $job['cursor_value'], true) ?: [];
        $page = max(1, (int) ($cursor['page'] ?? 1));
        $state = (string) $job['state'];
        $processed = (int) $job['processed_count'];
        $created = (int) $job['created_count'];
        $updated = (int) $job['updated_count'];
        $errors = (int) $job['error_count'];
        $finished = in_array($state, ['completed', 'completed_with_errors'], true);
        $paged = isset($cursor['page_end']) && !isset($cursor['ids']);
        $lastPage = (int) ($cursor['last_page'] ?? ($paged ? $page - 1 : ($finished ? $page : 0)));
        $donePages = $paged ? $lastPage : (int) ($lastPage > 0);
        $skipCount = ($job['resource_type'] ?? '') === 'scenario' ? (int) ($cursor['skipped'] ?? 0)
            : max(0, $processed - $created - $updated - $errors);
        return [
            'state' => $state, 'page' => $page, 'lastPage' => $lastPage, 'donePages' => $donePages,
            'pageTotal' => $paged ? (int) ($cursor['page_total'] ?? 0) : 1,
            'processed' => $processed, 'created' => $created, 'updated' => $updated, 'skipped' => $skipCount, 'errors' => $errors,
            'category' => (int) ($cursor['t'] ?? 0), 'hours' => (int) ($cursor['h'] ?? 0),
            'scope' => isset($cursor['ids']) ? '选中资源' : ($paged ? '分页采集' : '单页采集'),
            'message' => (string) ($job['error_message'] ?? ''),
        ];
    }

    private function form(?array $item, string $resourceType): Response
    {
        return view('/admin/collections/edit', [
            'item' => $item ?? ['id' => 0, 'name' => '', 'endpoint' => '', 'source_type' => $resourceType === 'scenario' ? 'feifei_json' : 'auto_json', 'resource_type' => $resourceType, 'media_source_id' => null, 'credential_ref' => '', 'category_mapping' => '{}', 'new_data_policy' => 'published', 'status' => 'disabled'],
            'videoSources' => Db::table('ffx_collection_sources')->where('resource_type', 'video')->where('status', '<>', 'deleted')->order('name')->select()->toArray(),
            'csrf' => $this->csrf->get(), 'isNew' => $item === null,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $endpoint = mb_substr(trim((string) $this->request->post('endpoint', '')), 0, 1000);
        if (!filter_var($endpoint, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new HttpException(422, '采集地址必须是 HTTP(S) URL');
        }
        $name = mb_substr(trim((string) $this->request->post('name', '')), 0, 255);
        if ($name === '') {
            throw new HttpException(422, '采集源名称不能为空');
        }
        $resourceType = $this->resourceType((string) $this->request->post('resource_type', 'video'));
        $mediaSourceId = null;
        if ($resourceType === 'scenario') {
            $candidate = max(0, (int) $this->request->post('media_source_id', 0));
            if ($candidate > 0) {
                $exists = Db::table('ffx_collection_sources')->where('id', $candidate)->where('resource_type', 'video')->where('status', '<>', 'deleted')->count();
                if ($exists !== 1) throw new HttpException(422, '关联的视频资源库不存在');
                $mediaSourceId = $candidate;
            }
        }
        return [
            'name' => $name, 'endpoint' => $endpoint,
            'source_type' => in_array((string) $this->request->post('source_type', ''), ['auto_json', 'feifei_json', 'maccms_json'], true) ? (string) $this->request->post('source_type') : 'auto_json',
            'resource_type' => $resourceType,
            'media_source_id' => $mediaSourceId,
            'credential_ref' => (($ref = trim((string) $this->request->post('credential_ref', ''))) !== '') ? mb_substr($ref, 0, 255) : null,
            'category_mapping' => '{}',
            'new_data_policy' => in_array((string) $this->request->post('new_data_policy', ''), ['published', 'draft', 'update_only'], true)
                ? (string) $this->request->post('new_data_policy') : 'published',
            'status' => $this->request->post('status', 'disabled') === 'enabled' ? 'enabled' : 'disabled',
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function localCategories(): array
    {
        return Db::table('ffx_categories')->where('content_type', 'media')->where('status', 'published')->whereNull('deleted_at')->order('sort_order')->select()->toArray();
    }

    /**
     * Suggest the four classic FeiFeiCMS video groups while keeping the final
     * choice visible and editable in the binding table.
     *
     * @param array<int, array<string, mixed>> $remoteCategories
     * @param array<int, array<string, mixed>> $localCategories
     * @return array<string, int>
     */
    private function suggestMapping(array $remoteCategories, array $localCategories): array
    {
        $localByName = [];
        foreach ($localCategories as $category) {
            $localByName[(string) $category['name']] = (int) $category['id'];
        }
        $parents = [];
        foreach ($remoteCategories as $category) {
            $parents[(string) $category['id']] = $category;
        }
        $suggestions = [];
        foreach ($remoteCategories as $category) {
            $id = (string) $category['id'];
            $name = (string) $category['name'];
            $parentName = (string) ($parents[(string) ($category['parent_id'] ?? '0')]['name'] ?? '');
            $haystack = $parentName . ' ' . $name;
            $localName = match (true) {
                str_contains($haystack, '动漫'), str_contains($haystack, '动画') => '动漫',
                str_contains($haystack, '综艺'), str_contains($haystack, '体育'), str_contains($haystack, '足球'), str_contains($haystack, '篮球'), str_contains($haystack, '网球'), str_contains($haystack, '斯诺克') => '综艺',
                str_contains($parentName, '电影'), str_contains($name, '电影'), str_ends_with($name, '片') => '电影',
                str_contains($haystack, '剧') => '电视剧',
                default => '',
            };
            if (isset($localByName[$localName])) {
                $suggestions[$id] = $localByName[$localName];
            }
        }
        return $suggestions;
    }

    private function requireSource(int $id, bool $lock = false): array
    {
        $query = Db::table('ffx_collection_sources')->where('id', $id);
        if ($lock) $query->lock(true);
        $row = $query->find();
        if ($row === null || $row['status'] === 'deleted') {
            throw new HttpException(404, '采集源不存在');
        }
        return $row;
    }

    private function resourceType(string $value): string
    {
        return $value === 'scenario' ? 'scenario' : 'video';
    }
}
