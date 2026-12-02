<?php

namespace Tests\Feature\Avvisi;

use App\Jobs\InviaRiepilogo;
use App\Models\AvvisoInAttesa;
use App\Models\Impostazione;
use App\Models\User;
use App\Support\Avvisi\ProssimoGiro;
use Database\Seeders\ImpostazioniSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TabelleRiferimentoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** 1.0.23: giri ogni 2 ore, due volte al giorno (mattino + pomeriggio) e del mattino. */
class GiriAvvisiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([TabelleRiferimentoSeeder::class, ImpostazioniSeeder::class, RolesAndPermissionsSeeder::class]);
        Cache::flush();
        foreach (['lun', 'mar', 'mer', 'gio', 'ven'] as $g) {
            Impostazione::set("orario_$g", '08:00-17:00');
        }
        Impostazione::set('orario_sab', '');
        Impostazione::set('orario_dom', '');
        Impostazione::set('digest_ora', '07:30');
        Impostazione::set('avvisi_ora_pomeriggio', '14:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function alle(string $ora, string $giorno = '2026-12-15'): Carbon
    {
        return Carbon::parse("$giorno $ora", 'Europe/Rome');
    }

    /** @param  list<Carbon>  $orari @return list<string> */
    private function hm(array $orari): array
    {
        return array_map(fn (Carbon $c) => $c->format('H:i'), $orari);
    }

    public function test_orari_due_ore(): void
    {
        // 08:00 è a mezz'ora dal mattino (07:30): lo copre quello (1.0.24).
        $this->assertSame(['10:00', '12:00', '14:00', '16:00', '17:00'], $this->hm(ProssimoGiro::daImpostazioni()->orariDueOre($this->alle('00:00'))));

        Impostazione::set('digest_ora', '06:00');
        $this->assertSame(['08:00', '10:00', '12:00', '14:00', '16:00', '17:00'], $this->hm(ProssimoGiro::daImpostazioni()->orariDueOre($this->alle('00:00'))));

        Impostazione::set('orario_mar', '07:30-17:00');
        $this->assertSame('08:00', $this->hm(ProssimoGiro::daImpostazioni()->orariDueOre($this->alle('00:00')))[0]);

        $this->assertSame([], ProssimoGiro::daImpostazioni()->orariDueOre($this->alle('00:00', '2026-12-19')));

        Impostazione::set('orario_mar', '08:00-16:20');
        $this->assertSame('16:30', $this->hm(ProssimoGiro::daImpostazioni()->orariDueOre($this->alle('00:00')))[5], 'chiusura al quarto d\'ora');

        Impostazione::set('digest_ora', '07:40');
        $this->assertSame('07:45', ProssimoGiro::daImpostazioni()->mattino($this->alle('00:00'))->format('H:i'));
    }

    public function test_giri_al_mattino_coincidente(): void
    {
        Impostazione::set('digest_ora', '08:00');

        $this->assertSame(['giorno', 'due_volte', 'due_ore'], ProssimoGiro::daImpostazioni()->giriAl($this->alle('08:00')));
    }

    public function test_giri_al_pomeriggio_e_negli_altri_quarti(): void
    {
        $giri = ProssimoGiro::daImpostazioni();

        $this->assertSame(['giorno', 'due_volte', 'due_ore'], $giri->giriAl($this->alle('07:30')));
        $this->assertSame(['due_volte', 'due_ore'], $giri->giriAl($this->alle('14:00')));
        $this->assertSame(['due_ore'], $giri->giriAl($this->alle('10:00')));
        $this->assertSame(['due_ore'], $giri->giriAl($this->alle('17:00')));
        $this->assertSame([], $giri->giriAl($this->alle('11:00')));
        $this->assertSame([], $giri->giriAl($this->alle('10:00', '2026-12-19')), 'sabato chiuso');
    }

    public function test_per_ritmo(): void
    {
        $giri = ProssimoGiro::daImpostazioni();
        $da = $this->alle('09:10');

        $this->assertSame('2026-12-15 10:00', $giri->perRitmo('due_ore', $da)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-15 14:00', $giri->perRitmo('due_volte', $da)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-16 07:30', $giri->perRitmo('giorno', $da)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-16 07:30', $giri->perRitmo('due_volte', $this->alle('15:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-15 10:00', $giri->perRitmo('ora', $da)->format('Y-m-d H:i'), 'legacy = due_ore');
        $this->assertNull($giri->perRitmo('subito', $da));
    }

    private function riga(User $u, string $ritmo, string $id): void
    {
        // Categoria col ritmo voluto: il giro riallinea le righe al ritmo della categoria (1.0.24).
        Impostazione::set('avvisi_ritmo_inattivita', 'giorno');
        AvvisoInAttesa::create([
            'id_notifica' => $id, 'destinatario_tipo' => 'utente', 'id_utente' => $u->id, 'email' => '',
            'categoria' => ['due_volte' => 'esiti', 'giorno' => 'inattivita'][$ritmo] ?? 'nuove', 'ritmo' => $ritmo, 'id_segnalazione' => 1,
            'tipo' => 'NuovaSegnalazioneNotification', 'notifica' => 'x', 'tentativi' => 0,
        ]);
    }

    public function test_un_solo_riepilogo_quando_i_giri_coincidono(): void
    {
        Queue::fake();
        $u = User::factory()->create();
        $this->riga($u, 'due_ore', 'n1');
        $this->riga($u, 'due_volte', 'n2');
        $this->riga($u, 'giorno', 'n3');
        Carbon::setTestNow($this->alle('14:00'));

        $this->artisan('avvisi:invia')->assertSuccessful();

        Queue::assertPushed(InviaRiepilogo::class, 1);
        $this->assertSame(2, AvvisoInAttesa::whereNotNull('giro')->count(), 'il giorno resta per domattina');
    }

    public function test_riga_legacy_ora_parte_col_giro_due_ore(): void
    {
        Queue::fake();
        $u = User::factory()->create();
        $this->riga($u, 'ora', 'n1');
        Carbon::setTestNow($this->alle('10:00'));

        $this->artisan('avvisi:invia')->assertSuccessful();

        $this->assertNotNull(AvvisoInAttesa::sole()->giro);
    }

    public function test_fuori_giro_non_parte_nulla(): void
    {
        Queue::fake();
        $u = User::factory()->create();
        $this->riga($u, 'due_ore', 'n1');
        Carbon::setTestNow($this->alle('11:00'));

        $this->artisan('avvisi:invia')->assertSuccessful();

        Queue::assertNothingPushed();
    }
}
