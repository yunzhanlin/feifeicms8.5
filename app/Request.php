<?php
namespace app;

// 应用请求对象类
class Request extends \think\Request
{
    public function hasSession(): bool
    {
        return isset($this->session);
    }
}
