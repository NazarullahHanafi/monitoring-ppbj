<?php

namespace Tests\Feature;

use App\Models\Ppbj;
use App\Models\PrReceiptApproval;
use App\Models\Sp;
use App\Models\Spph;
use App\Models\Torpr;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ProcurementYearRolloverTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_year_starts_with_empty_lists_and_old_procurement_stays_accessible(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 23:59:59', 'Asia/Jakarta'));
        $umum = User::factory()->create(['department' => 'umum', 'role' => 'superadmin']);
        $ops = User::factory()->create(['department' => 'operasional', 'role' => 'superadmin']);
        $prNumber = 'PKB/PR-26/CON/0999';
        $old = Ppbj::create([
            'ppbj_no' => $prNumber, 'tgl_ppbj' => '2026-12-31', 'uraian' => 'Pengadaan Desember',
            'general_registration_number' => 'REG-UMUM/2026/999',
        ]);
        $sp = Sp::create([
            'nomor_sp' => '999/PKU-XII/SP/2026', 'sequence_number' => 999, 'tanggal_sp' => '2026-12-31',
            'nomor_pr' => $prNumber, 'deskripsi_pengadaan' => 'Pesanan Desember', 'nama_vendor' => 'Vendor', 'pic' => $umum->name,
        ]);
        $spph = Spph::create([
            'nomor_spph' => '999/PKU-XII/SPPH/2026', 'sequence_number' => 999, 'tanggal' => '2026-12-31',
            'nomor_pr' => $prNumber, 'deskripsi_pengadaan' => 'Penawaran Desember', 'nama_vendor' => 'Vendor', 'pic' => $umum->name,
        ]);
        $tor = Torpr::create([
            'nomor_pr' => $prNumber, 'tanggal_pr' => null, 'tujuan_pengadaan' => 'TOR Desember', 'created_by_user_id' => $ops->id,
        ]);
        $approval = PrReceiptApproval::create([
            'torpr_id' => $tor->id, 'status' => 'APPROVED', 'requested_at' => now(), 'requested_by_user_id' => $ops->id,
        ]);

        $this->actingAs($umum)->get(route('sp.index'))->assertOk()->assertViewHas('sps', fn ($rows) => $rows->total() === 1);
        $this->travel(1)->second();
        foreach ([
            ['ppbj.index', 'ppbj', $umum, $old->id],
            ['sp.index', 'sps', $umum, $sp->id],
            ['spph.index', 'spphs', $umum, $spph->id],
            ['approval.pr.index', 'rows', $umum, $approval->id],
            ['torpr.index', 'rows', $ops, $tor->id],
        ] as [$name, $variable, $user, $id]) {
            $this->actingAs($user)->get(route($name))
                ->assertOk()->assertSee('Tahun pengadaan 2027')
                ->assertViewHas($variable, fn ($rows) => $rows->total() === 0);
            $this->get(route($name, ['tahun' => 2026]))
                ->assertOk()->assertSee('Arsip 2026')
                ->assertViewHas($variable, fn ($rows) => (int) $rows->first()?->id === $id);
        }

        $this->actingAs($umum)->get(route('ppbj.index', ['search' => $prNumber]))
            ->assertOk()->assertViewHas('ppbj', fn ($rows) => $rows->total() === 1);
        foreach (['sp' => $sp, 'spph' => $spph] as $kind => $document) {
            $this->getJson(route($kind.'.poll'))->assertOk()->assertJsonCount(0, 'rows');
            $this->getJson(route($kind.'.poll', ['tahun' => 2026]))->assertOk()->assertJsonPath('rows.0.id', $document->id);
            $this->getJson(route($kind.'.suggest-nomor'))->assertOk()
                ->assertJsonPath('suggestions.0', '001/PKU-I/'.strtoupper($kind).'/2027');
            $archive = $this->get(route($kind.'.export', ['tahun' => 2026]))->assertOk()->streamedContent();
            $this->assertStringContainsString($document->getAttribute('nomor_'.$kind), $archive);
        }

        $this->getJson(route('ppbj.report.data'))->assertOk()->assertJsonPath('stats.total', 0);
        $this->getJson(route('ppbj.report.data', ['tahun' => 2026, 'period' => 'yearly', 'start_date' => '2026']))
            ->assertOk()->assertJsonPath('stats.total', 1);
        $this->getJson(route('sp.poll', ['tahun' => ['2026']]))->assertUnprocessable();
        $this->assertDatabaseHas('ppbj', ['id' => $old->id, 'general_registration_number' => 'REG-UMUM/2026/999']);
        $this->assertDatabaseHas('sps', ['id' => $sp->id, 'nomor_pr' => $prNumber, 'deleted_at' => null]);
        $this->assertDatabaseHas('spphs', ['id' => $spph->id, 'nomor_pr' => $prNumber, 'deleted_at' => null]);
    }

    public function test_registration_allocates_the_new_year_and_continues_past_999(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['department' => 'umum', 'role' => 'superadmin']));
        Ppbj::create(['ppbj_no' => 'PR-LAMA', 'general_registration_number' => 'REG-UMUM/2026/999']);
        $this->postJson(route('ppbj.store'), ['ppbj_no' => 'PKB/PR-27/CON/0001', 'uraian' => 'Pengadaan baru'])
            ->assertOk();
        $this->assertDatabaseHas('ppbj', [
            'ppbj_no' => 'PKB/PR-27/CON/0001', 'general_registration_number' => 'REG-UMUM/2027/001',
        ]);

        Ppbj::create(['ppbj_no' => 'PR-999', 'general_registration_number' => 'REG-UMUM/2027/999']);
        Ppbj::create(['ppbj_no' => 'PR-1000', 'general_registration_number' => 'REG-UMUM/2027/1000']);
        $this->postJson(route('ppbj.store'), ['ppbj_no' => 'PKB/PR-27/CON/0002', 'uraian' => 'Pengadaan berikut'])
            ->assertOk();
        $this->assertDatabaseHas('ppbj', [
            'ppbj_no' => 'PKB/PR-27/CON/0002', 'general_registration_number' => 'REG-UMUM/2027/1001',
        ]);
    }
}
