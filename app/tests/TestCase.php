<?php

namespace Tests;

use App\Services\Claude\ClienteClaude;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Fortify\Features;
use Tests\Support\ClaudeFalso;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Nenhum teste chama a API de verdade.
        $this->app->instance(ClienteClaude::class, new ClaudeFalso);
        // Nem roda programas de verdade (Whisper, zbar): cada teste simula os que usa.
        Process::fake(['__nenhum__' => Process::result()]);
        Process::preventStrayProcesses();
        // Nenhum teste acessa a internet (SEFAZ etc.): só respostas simuladas com Http::fake.
        Http::preventStrayRequests();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
