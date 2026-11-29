<?php

namespace App\Console\GeoFlowCli;

final class GeoHandler
{
    public function __construct(private readonly CommandRuntime $runtime) {}

    public function handle(): int
    {
        $arguments = $this->runtime->context->positionals;
        $id = fn (): int => $this->runtime->positiveId($arguments[2] ?? null, '资源 ID');

        return match ($arguments[1]) {
            'observations' => $this->runtime->send('geo.observations', ['project' => $id()]),
            'action-status' => $this->runtime->send(
                'geo.action-status',
                ['action' => $id()],
                body: $this->runtime->jsonBody(),
                idempotencyKey: $this->runtime->idempotencyKey(),
            ),
            'action-draft' => $this->runtime->send(
                'geo.action-draft',
                ['action' => $id()],
                body: $this->runtime->jsonBody(),
                idempotencyKey: $this->runtime->idempotencyKey(),
            ),
        };
    }
}