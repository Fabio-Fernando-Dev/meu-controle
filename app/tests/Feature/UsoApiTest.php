<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UsoApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UsoApiTest extends TestCase
{
    use RefreshDatabase;

    private function uso(User $u, string $tipo, float $usd, string $quando): void
    {
        $uso = UsoApi::create([
            'user_id' => $u->id, 'tipo' => $tipo, 'modelo' => 'claude-opus-5-5',
            'tokens_entrada' => 2000, 'tokens_saida' => 1000, 'custo_usd' => $usd,
        ]);
        $uso->forceFill(['created_at' => $quando])->save();
    }

    public function test_totais_do_mes_por_tipo_e_em_reais()
    {
        $this->travelTo('2026-12-15 10:00');
        config(['services.anthropic.usd_brl' => 5.0]);
        $bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
        $this->uso($bruno, 'foto', 0.03, '2026-12-02 09:00');
        $this->uso($ana, 'foto', 0.05, '2026-12-10 09:00');
        $this->uso($bruno, 'audio', 0.02, '2026-12-14 09:00');
        $this->uso($bruno, 'foto', 1.00, '2026-11-30 23:00'); // mês passado
        $this->uso($bruno, 'foto', 9.00, '2026-05-01 09:00'); // fora dos 6 meses

        $this->actingAs($bruno)->get(route('uso-api.edit'))
            ->assertInertia(fn (Assert $p) => $p
                ->component('settings/UsoApi')
                ->where('cotacao', 5)
                ->where('mes.leituras', 3)
                ->where('mes.usd', 0.1)
                ->where('mes.brl', 0.5)
                ->where('mes.por_tipo.foto.leituras', 2)
                ->where('mes.por_tipo.foto.brl', 0.4)
                ->where('mes.por_tipo.audio.brl', 0.1)
                ->has('meses', 6)
                ->where('meses.0.mes', '2026-12-01')
                ->where('meses.1.mes', '2026-11-01')
                ->where('meses.1.usd', 1)
                ->where('meses.5.mes', '2026-07-01')
                ->where('meses.5.leituras', 0)
                ->has('ultimas', 5)
                ->where('ultimas.0.quem', 'Bruno')
                ->where('ultimas.1.quem', 'Bruno')
                ->where('ultimas.0.brl', 45));
    }

    public function test_sem_uso_e_exige_login()
    {
        $this->get(route('uso-api.edit'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())->get(route('uso-api.edit'))
            ->assertInertia(fn (Assert $p) => $p->where('mes.leituras', 0)->has('ultimas', 0));
    }
}
