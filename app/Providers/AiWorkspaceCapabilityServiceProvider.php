<?php

namespace App\Providers;

use App\Services\AiWorkspace\AiCapabilityExecutor;
use App\Services\AiWorkspace\Capabilities\AiWorkspaceCapabilityDriver;
use Illuminate\Support\ServiceProvider;

class AiWorkspaceCapabilityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 能力驱动接口此前没有容器绑定，AI 工作台执行能力动作时会 500。
        $this->app->bind(AiWorkspaceCapabilityDriver::class, AiCapabilityExecutor::class);
    }
}
