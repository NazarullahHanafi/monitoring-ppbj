<?php

namespace App\Http\Controllers;

use App\Models\Ppbj;
use App\Models\Sp;
use App\Models\Spph;
use App\Models\SpphItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ProcurementJourneyService;
use App\Services\SpphPrintPolicy;
use App\Support\CacheBatch;
use App\Support\PrintPreviewFile;
use App\Support\PrintSelectionInput;
use App\Support\ProcurementDocumentFilters;
use App\Support\ProcurementDocumentSearch;
use App\Support\ProcurementExportRows;
use App\Support\ProcurementFormInput;
use App\Traits\HasPresence;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use ZipArchive;

class SpphController extends Controller
{
    use HasPresence;

    /** @var array<string, string|null> Cache kecil per-request untuk mencegah query vendor SP berulang. */
    private array $activeSpVendorCache = [];

    public function printContext(Request $request, Spph $spph)
    {
        PrintSelectionInput::validate($request->query());
        $context = app(SpphPrintPolicy::class)->context($spph);
        $context['can_manage'] = ! $request->user()->isReadOnly();
        if ($request->query('signing_mode') !== null) {
            $context['selection'] = app(SpphPrintPolicy::class)->validate($request, $context)['query'];
        }

        return response()->json($context)
            ->header('Cache-Control', 'private, no-store');
    }

    private function automaticPrintSigner(Request $request, Spph $spph): array
    {
        $key = 'spph_print_selection:'.$spph->id;
        if ($selection = $request->attributes->get($key)) {
            return $selection;
        }
        PrintSelectionInput::validate($request->query());
        $selection = app(SpphPrintPolicy::class)->validate($request, app(SpphPrintPolicy::class)->context($spph));
        $request->attributes->set($key, $selection);
        if ($selection['signing_mode'] === 'manual') {
            \App\Models\ActivityLog::create(['user_id' => $request->user()->id, 'model_type' => Spph::class,
                'model_id' => $spph->id, 'action' => 'manual_print_signer',
                'description' => 'Permintaan cetak SPPH dengan pilihan penandatangan manual',
                'changes' => ['number' => $spph->nomor_spph, 'name' => $selection['name'], 'title' => $selection['title'],
                    'reason' => $selection['manual_reason'], 'amount' => $selection['amount_valid'] ? $selection['amount'] : null,
                    'amount_valid' => $selection['amount_valid'], 'pr_count' => $selection['pr_count'], 'rule' => $selection['rule']]]);
        }

        return $selection;
    }

    protected function presenceKey(): string
    {
        return 'spph:presence';
    }

    // =========================================================
    // INDEX
    // =========================================================
    public function index(Request $request)
    {
        $procurementYear = $this->listYear($request);
        $filters = ProcurementDocumentFilters::read($request, true);
        $search = ProcurementDocumentSearch::term($request);
        $pic = $filters['pic'];
        $vendorFilter = $filters['vendor'];
        $dari = $filters['dari'];
        $sampai = $filters['sampai'];

        $referenceData = CacheBatch::remember([
            'vendors:active' => fn () => Vendor::active()
                ->select(['id', 'nama_vendor'])
                ->orderBy('nama_vendor')
                ->get(),
            'pics:umum' => fn () => User::where('department', 'umum')
                ->orderBy('name')
                ->pluck('name')
                ->toArray(),
            'satuans:all' => fn () => \App\Models\Satuan::orderBy('nama_satuan')
                ->pluck('nama_satuan')
                ->toArray(),
        ], 3600);

        $vendors = $referenceData['vendors:active'];
        $pics = $referenceData['pics:umum'];
        $satuans = $referenceData['satuans:all'];
        $yearQuery = Spph::query();
        \App\Support\ProcurementYear::apply($yearQuery, $procurementYear, 'spphs.tanggal', 'spphs.created_at');
        $numberKey = 'spph:last_nomor';
        if ($procurementYear !== 'all') {
            $numberKey .= ':'.$procurementYear.':'.Cache::get('spph:last_nomor:version', '1');
        }
        $lastSpph = Cache::remember($numberKey, 3600, fn () => (clone $yearQuery)->withTrashed()
            ->orderByDesc('sequence_number')->first(['nomor_spph']));
        $lastNomor = $lastSpph?->nomor_spph;

        $spphs = ProcurementDocumentSearch::apply($yearQuery, $search)->select([
            'id',
            'nomor_spph',
            'tanggal',
            'nomor_pr',
            'nama_vendor',
            'vendor_names',
            'deskripsi_pengadaan',
            'pic',
            'sequence_number',
        ])->with(['ppbjs:id,ppbj_no'])
            ->when($pic !== '', fn ($q) => $q->where('pic', $pic))
            ->when($vendorFilter !== '', fn ($q) => $this->applyVendorFilter($q, $vendorFilter))
            ->when($dari, fn ($q) => $q->where('tanggal', '>=', $dari))
            ->when($sampai, fn ($q) => $q->where('tanggal', '<=', $sampai))
            ->orderBy('id', 'desc')
            ->paginate(10)
            ->withQueryString();

        $onboardingSeen = Cache::has('spph_onboarding_'.auth()->id());
        $itemSearchHints = ProcurementDocumentSearch::itemHints($spphs->getCollection(), $search, false);
        $detailSummaries = app(\App\Services\ProcurementDetailService::class)->summaries($spphs->getCollection(), 'spph');
        $attachmentSearchHints = ProcurementDocumentSearch::attachmentHints($spphs->getCollection(), $search, false);

        return view('spph.index', compact(
            'vendors',
            'pics',
            'satuans',
            'spphs',
            'lastNomor',
            'search',
            'pic',
            'vendorFilter',
            'dari',
            'sampai',
            'onboardingSeen',
            'itemSearchHints',
            'detailSummaries',
            'attachmentSearchHints',
            'procurementYear'
        ));
    }

    private function listYear(Request $request): int|string
    {
        return \App\Support\ProcurementYear::selected($request, ['search', 'dari', 'sampai']);
    }

    /**
     * Statistik vendor hanya dibutuhkan ketika modal tambah/edit dibuka.
     * Memisahkannya dari index mengurangi beban render dan ukuran HTML awal.
     */
    public function vendorUsageStatsJson()
    {
        return response()->json([
            'stats' => (object) $this->vendorUsageStats(),
        ])->header('Cache-Control', 'private, no-store');
    }

    // =========================================================
    // PPBJ OPTIONS (Select2 AJAX)
    // =========================================================
    public function getPpbjOptions(Request $request)
    {
        $request->validate(['q' => ['bail', 'nullable', 'string', 'max:160']]);
        $search = trim((string) $request->query('q', ''));

        $query = DB::table('ppbj')
            ->select(['ppbj_no', 'uraian', 'portofolio', 'buyer', 'total_sebelum_ppn'])
            ->where('status', '!=', 'CANCELLED')
            ->where(function ($q) {
                $q->whereNull('spph_rfq_1')->orWhere('spph_rfq_1', '');
            });

        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw("ppbj_no LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("uraian LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $results = $query->orderBy('ppbj_no', 'desc')->limit(50)->get()
            ->map(fn ($r) => [
                'id' => $r->ppbj_no,
                'text' => $r->ppbj_no.($r->uraian ? ' — '.Str::limit($r->uraian, 40) : ''),
                'uraian' => $r->uraian,
                'portofolio' => $r->portofolio,
                'buyer' => $r->buyer,
                'total_sebelum_ppn' => $r->total_sebelum_ppn,
            ]);

        return response()->json(['results' => $results])->header('Cache-Control', 'private, no-store');
    }

    // =========================================================
    // CHECK PPBJ STATUS
    // =========================================================
    public function checkPpbjStatus(Request $request)
    {
        $request->validate([
            'ppbj_no' => ['bail', 'nullable', 'string', 'max:255'],
            'ppbj_nos' => ['bail', 'nullable', 'array', 'max:20'],
            'ppbj_nos.*' => ['bail', 'required', 'string', 'max:255'],
        ]);
        $ppbjNumbers = collect($request->input('ppbj_nos', []))
            ->map(fn ($number) => trim((string) $number))
            ->filter(fn ($number) => $number !== '')
            ->unique()
            ->take(20)
            ->values();

        if ($ppbjNumbers->isEmpty() && $request->filled('ppbj_no')) {
            $ppbjNumbers->push(trim((string) $request->input('ppbj_no')));
        }

        if ($ppbjNumbers->isEmpty()) {
            return response()->json(['status' => 'empty'])->header('Cache-Control', 'private, no-store');
        }

        $positions = array_flip($ppbjNumbers->all());
        $ppbjs = DB::table('ppbj')
            ->select(['ppbj_no', 'status', 'spph_rfq_1', 'uraian', 'portofolio', 'buyer', 'total_sebelum_ppn'])
            ->whereIn('ppbj_no', $ppbjNumbers)
            ->get()
            ->sortBy(fn ($ppbj) => $positions[$ppbj->ppbj_no] ?? PHP_INT_MAX)
            ->values();

        if ($ppbjs->count() !== $ppbjNumbers->count()) {
            return response()->json(['status' => 'manual', 'message' => 'Salah satu nomor PPBJ tidak ditemukan.'])->header('Cache-Control', 'private, no-store');
        }

        if ($cancelled = $ppbjs->first(fn ($ppbj) => $ppbj->status === 'CANCELLED')) {
            return response()->json(['status' => 'cancelled', 'message' => "PPBJ {$cancelled->ppbj_no} sudah di-CANCELLED!"])->header('Cache-Control', 'private, no-store');
        }

        $primary = $ppbjs->first();
        $linked = $ppbjs->first(fn ($ppbj) => filled($ppbj->spph_rfq_1));
        $items = $ppbjs->map(fn ($ppbj) => [
            'ppbj_no' => $ppbj->ppbj_no,
            'uraian' => trim((string) ($ppbj->uraian ?? '')),
            'portofolio' => $ppbj->portofolio,
            'buyer' => $ppbj->buyer,
            'nilai' => (float) ($ppbj->total_sebelum_ppn ?? 0),
        ])->values();
        $mergedDescription = $items->count() === 1
            ? (string) ($items->first()['uraian'] ?? '')
            : $items->map(fn ($item, $index) => ($index + 1).'. '.$item['ppbj_no'].' - '.($item['uraian'] ?: 'Tanpa uraian'))
                ->implode("\n");

        return response()->json([
            'status' => $linked ? 'already_linked' : 'available',
            'message' => $linked
                ? "PPBJ {$linked->ppbj_no} sudah terhubung dengan SPPH: {$linked->spph_rfq_1}"
                : ($ppbjs->count() > 1 ? "{$ppbjs->count()} PPBJ siap digabungkan ke satu SPPH" : 'PPBJ tersedia'),
            'linked_spph' => $linked?->spph_rfq_1,
            'uraian' => $primary->uraian,
            'portofolio' => $primary->portofolio,
            'buyer' => $primary->buyer,
            'total_sebelum_ppn' => (float) $items->sum('nilai'),
            'primary_total_sebelum_ppn' => (float) ($primary->total_sebelum_ppn ?? 0),
            'package_count' => $items->count(),
            'package_items' => $items->all(),
            'merged_description' => $mergedDescription,
            'primary_ppbj_no' => $primary->ppbj_no,
        ])->header('Cache-Control', 'private, no-store');
    }

    // =========================================================
    // EXPORT CSV
    // =========================================================
    public function export(Request $request)
    {
        $filters = ProcurementDocumentFilters::read($request, true);
        $search = ProcurementDocumentSearch::term($request);
        $pic = $filters['pic'];
        $vendorFilter = $filters['vendor'];
        $dari = $filters['dari'];
        $sampai = $filters['sampai'];

        $query = Spph::query();
        \App\Support\ProcurementYear::apply($query, $this->listYear($request), 'spphs.tanggal', 'spphs.created_at');
        $query = ProcurementDocumentSearch::apply($query, $search)
            ->when($pic !== '', fn ($q) => $q->where('pic', $pic))
            ->when($vendorFilter !== '', fn ($q) => $this->applyVendorFilter($q, $vendorFilter))
            ->when($dari, fn ($q) => $q->where('tanggal', '>=', $dari))
            ->when($sampai, fn ($q) => $q->where('tanggal', '<=', $sampai))
            ->select(['id', 'nomor_spph', 'tanggal', 'nomor_pr', 'nama_vendor', 'vendor_names', 'deskripsi_pengadaan', 'pic']);
        $query = ProcurementExportRows::snapshot($query);

        $filename = 'SPPH_'.now()->format('Ymd_His').'.csv';
        $headers = ['No', 'Nomor SPPH', 'Tanggal', 'Nomor PR', 'Nama Vendor', 'Deskripsi Pengadaan', 'PIC'];

        $callback = function () use ($query, $headers) {
            $data = ProcurementExportRows::rows($query);
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $headers);
            foreach ($data as $i => $row) {
                fputcsv($file, \App\Support\Csv::row([
                    $i + 1,
                    $row->nomor_spph,
                    $row->tanggal?->format('d/m/Y'),
                    $row->nomor_pr,
                    implode(', ', $row->print_vendor_names),
                    $row->deskripsi_pengadaan,
                    $row->pic,
                ]));
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    // =========================================================
    // CHECK NOMOR (real-time)
    // =========================================================
    public function checkNomor(Request $request)
    {
        $this->validateNumberLookup($request);
        $originalNomor = trim($request->get('nomor', ''));
        $nomor = $this->normalizeNumberPeriod($originalNomor, $request->get('tanggal'), 'SPPH');
        $excludeId = (int) $request->get('exclude_id', 0);
        $tanggal = $request->get('tanggal');

        if (! $nomor) {
            return response()->json(['status' => 'empty'])->header('Cache-Control', 'private, no-store');
        }

        $version = Cache::get('spph:number-check:version', '1');
        $cacheKey = 'spph:check:'.md5($version.':'.$originalNomor.':'.$nomor.':'.$excludeId.':'.$tanggal);

        $result = Cache::remember($cacheKey, 30, function () use ($nomor, $originalNomor, $excludeId, $tanggal) {
            $exists = Spph::withTrashed()
                ->where('nomor_spph', $nomor)
                ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
                ->exists();

            if ($exists) {
                return [
                    'status' => 'duplicate',
                    'message' => "Nomor \"{$nomor}\" sudah digunakan!",
                    'normalized_nomor' => $nomor !== $originalNomor ? $nomor : null,
                ];
            }

            $seqInput = $this->extractSeq($nomor);
            $warning = null;

            if ($seqInput !== null) {
                $lastNomor = Spph::withTrashed()
                    ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
                    ->orderBy('sequence_number', 'desc')->value('nomor_spph');

                if ($lastNomor) {
                    $lastSeq = $this->extractSeq($lastNomor);
                    if ($lastSeq !== null) {
                        [$year] = $this->periodFromDate($tanggal);
                        $expectedSeq = $this->nextAvailableSequence($excludeId, $year);
                        if ($seqInput < $expectedSeq) {
                            $warning = "Nomor ini ({$seqInput}) lebih kecil dari urutan berikutnya ({$expectedSeq}).";
                        } elseif ($seqInput > $expectedSeq) {
                            $warning = 'Nomor boleh lompat, tetapi sistem otomatis berikutnya tetap akan menyarankan '.$this->replaceSequenceInNumber($nomor, $expectedSeq).' agar celah nomor tidak hilang.';
                        }
                    }
                }
            }

            if ($nomor !== $originalNomor) {
                $warning = "Nomor otomatis disesuaikan dengan tanggal dokumen menjadi {$nomor}.";
            }

            return [
                'status' => 'ok',
                'warning' => $warning,
                'normalized_nomor' => $nomor !== $originalNomor ? $nomor : null,
            ];
        });

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    // =========================================================
    // SUGGEST NOMOR
    // =========================================================
    public function suggestNomor(Request $request)
    {
        $this->validateNumberLookup($request);
        [$year, $roman] = $this->periodFromDate($request->query('tanggal'));

        $nextSeq = $this->nextAvailableSequence(null, $year);
        $lastNomor = Spph::withTrashed()
            ->where('nomor_spph', 'like', "%/SPPH/{$year}")
            ->orderBy('sequence_number', 'desc')
            ->value('nomor_spph');

        return response()->json([
            'suggestions' => [sprintf('%03d/PKU-%s/SPPH/%d', $nextSeq, $roman, $year)],
            'last' => $lastNomor,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function validateNumberLookup(Request $request): void
    {
        // Preserve the existing unusual-date confirmation when saving documents.
        $request->validate([
            'nomor' => ['bail', 'nullable', 'string', 'max:255'],
            'tanggal' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'exclude_id' => ['bail', 'nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
        ]);
    }

    // =========================================================
    // POLL (real-time)
    // =========================================================
    public function poll(Request $request)
    {
        $request->validate([
            'last_id' => ['bail', 'sometimes', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'summary' => ['bail', 'sometimes', 'boolean'],
        ]);
        $summary = $request->boolean('summary');

        $query = Spph::query();
        \App\Support\ProcurementYear::apply($query, $this->listYear($request), 'spphs.tanggal', 'spphs.created_at');
        $rows = $query->select($summary ? ['id'] : ['id', 'nomor_spph', 'tanggal', 'nomor_pr', 'nama_vendor', 'vendor_names', 'deskripsi_pengadaan', 'pic'])
            ->where('id', '>', (int) $request->input('last_id', 0))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn ($r) => $summary ? ['id' => $r->id] : [
                'id' => $r->id,
                'nomor_spph' => $r->nomor_spph,
                'tanggal' => $r->tanggal?->format('d/m/Y'),
                'nomor_pr' => $r->nomor_pr ?? '-',
                'nama_vendor' => $r->nama_vendor,
                'vendor_names' => $r->print_vendor_names,
                'vendor_label' => implode(', ', $r->print_vendor_names),
                'vendor_count' => count($r->print_vendor_names),
                'deskripsi_pengadaan' => Str::limit($r->deskripsi_pengadaan, 100),
                'pic' => $r->pic,
            ]);

        return response()->json(['rows' => $rows])->header('Cache-Control', 'no-store, private');
    }

    // =========================================================
    // STORE
    // =========================================================
    public function store(Request $request)
    {
        ProcurementFormInput::validate($request, false);
        $this->normalizePpbjSelection($request);
        $request->merge([
            'nomor_spph' => $this->normalizeNumberPeriod($request->input('nomor_spph', ''), $request->input('tanggal'), 'SPPH'),
        ]);

        $request->validate([
            'nomor_spph' => ['required', 'string', 'max:60', Rule::unique('spphs', 'nomor_spph')],
            'tanggal' => 'required|date',
            'nomor_pr' => ['nullable', 'string', 'max:100', Rule::unique('spphs', 'nomor_pr')],
            'nomor_prs' => 'bail|nullable|array|max:20|exists:ppbj,ppbj_no',
            'nomor_prs.*' => 'required|string|max:100|distinct',
            'nomor_pr_type' => 'nullable|in:ppbj,manual',
            'nama_vendor' => 'nullable|string|max:255',
            'vendor_names' => 'required_without:nama_vendor|array|max:20',
            'vendor_names.*' => 'nullable|string|max:255',
            'deskripsi_pengadaan' => 'required|string',
            'pic' => 'required|string|max:100',
            'vendor_baru' => 'nullable|string|max:255',
            'items' => 'nullable|array|max:20',
            'items.*.nama_barang' => 'nullable|string|max:60000',
            'items.*.satuan' => 'nullable|string|max:50',
            'items.*.jumlah' => 'nullable|string|max:50',
            'items.*.tgl_pemenuhan' => 'nullable|date',
        ]);

        $this->validateNumberPeriod($request->nomor_spph, $request->tanggal, 'SPPH', 'nomor_spph');

        $ppbjNumbers = $this->selectedPpbjNumbers($request);
        $nomorPr = $request->nomor_pr_type === 'ppbj'
            ? ($ppbjNumbers[0] ?? null)
            : ($request->nomor_pr ?: null);
        $nomorPrType = $request->nomor_pr_type;

        try {
            return DB::transaction(function () use ($request, $nomorPr, $nomorPrType, $ppbjNumbers) {
                // A transaction retry must read final vendors again.
                $this->activeSpVendorCache = [];
                $ppbjRecords = collect();

                if ($nomorPrType === 'ppbj' && $ppbjNumbers) {
                    $ppbjRecords = $this->lockSpphPpbjs($ppbjNumbers);

                    if ($error = $this->spphPpbjConflict($request, $ppbjNumbers, $ppbjRecords)) {
                        return $error;
                    }
                }

                $vendorNames = $this->resolveVendorNames($request);
                $vendorName = $vendorNames[0];

                $seq = $this->extractSeq($request->nomor_spph) ?? $this->nextAvailableSequence(null, (int) ($this->numberPeriodFromNomor($request->nomor_spph, 'SPPH')['year'] ?? now()->year));
                $spph = Spph::create([
                    'nomor_spph' => $request->nomor_spph,
                    'sequence_number' => $seq,
                    'created_by_user_id' => auth()->id(),
                    'tanggal' => $request->tanggal,
                    'nomor_pr' => $nomorPr,
                    'nama_vendor' => $vendorName,
                    'vendor_names' => $vendorNames,
                    'deskripsi_pengadaan' => $request->deskripsi_pengadaan,
                    'pic' => $request->pic,
                ]);

                $this->syncItems($spph, $request->input('items', []));
                app(\App\Services\ProcurementDetailService::class)->sync($spph, $request);

                if ($nomorPrType === 'ppbj' && $ppbjRecords->isNotEmpty()) {
                    $this->syncSpphPpbjs($spph, $ppbjRecords);

                    $journeyMessage = count($ppbjNumbers) > 1
                        ? "Umum membuat SPPH gabungan {$spph->nomor_spph} untuk ".count($ppbjNumbers).' PR/PPBJ.'
                        : "Umum membuat SPPH {$spph->nomor_spph}.";

                    foreach ($ppbjRecords as $ppbjRecord) {
                        app(ProcurementJourneyService::class)->notifyByPrNumber(
                            $ppbjRecord->ppbj_no,
                            'spph_created',
                            'SPPH dibuat oleh Umum',
                            $journeyMessage,
                            [
                                'progress' => 'SPPH/RFQ',
                                'document_no' => $spph->nomor_spph,
                                'vendors' => $vendorNames,
                            ],
                            $request->user()
                        );
                    }
                }

                $this->invalidateSpphIndexCaches();

                return $this->formSuccess($request, route('spph.index'), 'Data SPPH berhasil disimpan!');
            }, 3);
        } catch (QueryException $e) {
            return $this->formError(
                $request,
                'nomor_pr',
                'Nomor SPPH atau nomor PR sudah dipakai oleh data lain. Silakan ambil nomor terbaru dan cek data terbaru.',
                409,
                ['conflict' => true]
            );
        }
    }

    // =========================================================
    // UPDATE
    // =========================================================
    public function update(Request $request, Spph $spph)
    {
        $currentUser = $request->user();
        $currentUserId = $currentUser?->id;

        if ((int) $spph->created_by_user_id !== (int) $currentUserId && ! $currentUser?->matchesOwnerLabel($spph->pic)) {
            $message = 'Data SPPH hanya bisa diedit oleh user pembuatnya.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            return back()->withErrors(['edit' => $message])->withInput();
        }

        ProcurementFormInput::validate($request, false);
        $this->normalizePpbjSelection($request);
        $request->merge([
            'nomor_spph' => $this->normalizeNumberPeriod($request->input('nomor_spph', ''), $request->input('tanggal'), 'SPPH'),
        ]);

        $request->validate([
            'nomor_spph' => ['required', 'string', 'max:60', Rule::unique('spphs', 'nomor_spph')->ignore($spph->id)],
            'tanggal' => 'required|date',
            'nomor_pr' => ['nullable', 'string', 'max:100', Rule::unique('spphs', 'nomor_pr')->ignore($spph->id)],
            'nomor_prs' => 'bail|nullable|array|max:20|exists:ppbj,ppbj_no',
            'nomor_prs.*' => 'required|string|max:100|distinct',
            'nomor_pr_type' => 'nullable|in:ppbj,manual',
            'nama_vendor' => 'nullable|string|max:255',
            'vendor_names' => 'required_without:nama_vendor|array|max:20',
            'vendor_names.*' => 'nullable|string|max:255',
            'deskripsi_pengadaan' => 'required|string',
            'pic' => 'required|string|max:100',
            'items' => 'nullable|array|max:20',
            'items.*.nama_barang' => 'nullable|string|max:60000',
            'items.*.satuan' => 'nullable|string|max:50',
            'items.*.jumlah' => 'nullable|string|max:50',
            'items.*.tgl_pemenuhan' => 'nullable|date',
        ]);

        $this->validateNumberPeriod($request->nomor_spph, $request->tanggal, 'SPPH', 'nomor_spph');

        $ppbjNumbers = $this->selectedPpbjNumbers($request);
        $nomorPr = $request->nomor_pr_type === 'ppbj'
            ? ($ppbjNumbers[0] ?? null)
            : ($request->nomor_pr ?: null);
        $nomorPrType = $request->nomor_pr_type;
        $oldNomorPr = $spph->nomor_pr;
        $oldVendorName = $spph->nama_vendor;
        $oldVendorSummary = $spph->vendor_summary;

        try {
            return DB::transaction(function () use ($request, $spph, $nomorPr, $nomorPrType, $oldVendorName, $oldVendorSummary, $ppbjNumbers) {
                $this->activeSpVendorCache = [];
                $newPpbjs = collect();
                $oldDocumentNumber = $spph->nomor_spph;
                $oldPpbjs = Ppbj::where('spph_rfq_1', $oldDocumentNumber)->lockForUpdate()->get();

                if ($nomorPrType === 'ppbj' && $ppbjNumbers) {
                    $newPpbjs = $this->lockSpphPpbjs($ppbjNumbers);

                    if ($error = $this->spphPpbjConflict($request, $ppbjNumbers, $newPpbjs, $oldDocumentNumber)) {
                        return $error;
                    }
                }

                $vendorNames = $this->resolveVendorNames($request);
                $vendorName = $vendorNames[0];
                $seq = $this->extractSeq($request->nomor_spph) ?? $spph->sequence_number;

                $spph->update([
                    'nomor_spph' => $request->nomor_spph,
                    'sequence_number' => $seq,
                    'tanggal' => $request->tanggal,
                    'nomor_pr' => $nomorPr,
                    'nama_vendor' => $vendorName,
                    'vendor_names' => $vendorNames,
                    'deskripsi_pengadaan' => $request->deskripsi_pengadaan,
                    'pic' => $request->pic,
                ]);

                $this->syncItems($spph, $request->input('items', []));
                app(\App\Services\ProcurementDetailService::class)->sync($spph, $request);

                $newIds = $newPpbjs->pluck('id')->all();
                foreach ($oldPpbjs->whereNotIn('id', $newIds) as $oldPpbj) {
                    $oldPpbj->spph_rfq_1 = null;
                    $oldPpbj->tgl_spph = null;
                    if (in_array(trim((string) $oldPpbj->penyedia_eksternal), [$oldVendorName, $oldVendorSummary], true)) {
                        $oldPpbj->penyedia_eksternal = $this->activeSpVendorForPpbj($oldPpbj);
                    }
                    $oldPpbj->save();
                }

                if ($nomorPrType === 'ppbj' && $newPpbjs->isNotEmpty()) {
                    $this->syncSpphPpbjs($spph, $newPpbjs);
                } else {
                    $spph->ppbjs()->sync([]);
                }

                $this->invalidateSpphIndexCaches();

                return $this->formSuccess($request, route('spph.index'), 'Data SPPH berhasil diperbarui!');
            }, 3);
        } catch (QueryException $e) {
            return $this->formError(
                $request,
                'nomor_pr',
                'Nomor SPPH atau nomor PR sudah dipakai oleh data lain. Silakan ambil nomor terbaru dan cek data terbaru.',
                409,
                ['conflict' => true]
            );
        }
    }

    // =========================================================
    // DESTROY
    // =========================================================
    public function destroy(Request $request, Spph $spph)
    {
        $request->validate([
            'creator_password' => ['required', 'string', 'min:1', 'max:255'],
            'archive_reason' => ['nullable', 'string', 'max:500'],
        ], [
            'creator_password.required' => 'Password pembuat SPPH wajib diisi untuk menghapus data.',
        ]);

        $user = $request->user();
        $spph->loadMissing('createdBy');
        $verifier = $spph->createdBy ?: $user;

        if (! $verifier) {
            return response()->json([
                'message' => 'User verifikasi tidak ditemukan, sehingga password tidak bisa dicek.',
            ], 422);
        }

        $currentUserId = $user?->id ?: 'guest';
        $ipHash = sha1((string) $request->ip());
        $attemptKey = "spph_delete_password_attempts:{$spph->id}:{$verifier->id}:{$currentUserId}:{$ipHash}";
        $lockKey = "spph_delete_password_lock:{$spph->id}:{$verifier->id}:{$currentUserId}:{$ipHash}";

        if ($lockedUntil = Cache::get($lockKey)) {
            $lockedUntilAt = Carbon::parse($lockedUntil);
            $retryAfter = (int) ceil(max(1, now()->diffInSeconds($lockedUntilAt, false)));

            return response()->json([
                'message' => 'Terlalu banyak percobaan password salah. Silakan coba lagi sekitar '.ceil($retryAfter / 60).' menit lagi.',
                'locked' => true,
                'retry_after' => $retryAfter,
                'locked_until' => $lockedUntilAt->toIso8601String(),
            ], 429);
        }

        if (! Hash::check((string) $request->creator_password, (string) $verifier->password)) {
            $attempts = ((int) Cache::get($attemptKey, 0)) + 1;
            $remainingAttempts = max(0, 3 - $attempts);
            Cache::put($attemptKey, $attempts, now()->addMinutes(15));

            if ($attempts >= 3) {
                $lockedUntil = now()->addMinutes(15);
                Cache::put($lockKey, $lockedUntil->toIso8601String(), $lockedUntil);
                Cache::forget($attemptKey);

                return response()->json([
                    'message' => 'Password salah 3 kali. Aksi hapus SPPH dikunci selama 15 menit.',
                    'locked' => true,
                    'retry_after' => 15 * 60,
                    'locked_until' => $lockedUntil->toIso8601String(),
                ], 429);
            }

            return response()->json([
                'message' => 'Password pembuat SPPH tidak sesuai. Sisa percobaan: '.$remainingAttempts.'.',
                'attempts_remaining' => $remainingAttempts,
            ], 422);
        }

        Cache::forget($attemptKey);
        Cache::forget($lockKey);

        $linkedPpbjs = $spph->ppbjs()->select(['ppbj.id', 'ppbj.ppbj_no', 'ppbj.awarding_sp'])->get();

        DB::transaction(function () use ($spph, $user, $verifier, $request, $linkedPpbjs) {
            \App\Models\ActivityLog::create([
                'user_id' => $user?->id,
                'model_type' => Spph::class,
                'model_id' => $spph->id,
                'action' => 'archived',
                'description' => 'SPPH dipindahkan ke tempat sampah: '.($spph->nomor_spph ?: 'SPPH-'.$spph->id),
                'changes' => [
                    'nomor_spph' => $spph->nomor_spph,
                    'nomor_pr' => $spph->nomor_pr,
                    'vendor' => $spph->nama_vendor,
                    'deleted_by' => $user?->email,
                    'verifier_email' => $verifier->email,
                    'ip' => $request->ip(),
                    'linked_ppbj' => $linkedPpbjs->pluck('ppbj_no')->all(),
                    'snapshot' => $spph->getAttributes(),
                ],
            ]);

            $spph->archived_by_user_id = $user?->id;
            $spph->archive_reason = trim((string) $request->input('archive_reason')) ?: 'Dipindahkan ke tempat sampah oleh user.';
            $spph->save();
            $spph->delete();
            $this->invalidateSpphIndexCaches();
        }, 3);

        return response()->json([
            'ok' => true,
            'message' => 'SPPH aman dipindahkan ke Tempat Sampah. SP lanjutan dan riwayat PR tetap dipertahankan.',
            'archived' => true,
            'affected_ppbj' => $linkedPpbjs->pluck('ppbj_no')->values(),
        ]);
    }

    public function trash(Request $request)
    {
        $user = $request->user();
        $query = Spph::onlyTrashed()
            ->with(['ppbjs' => fn ($relation) => $relation->select([
                'ppbj.id', 'ppbj.ppbj_no', 'ppbj.awarding_sp', 'ppbj.do_no', 'ppbj.bpg_no', 'ppbj.no_invoice',
            ])])
            ->orderByDesc('deleted_at');

        if (! $user?->canAccessOwnerCenter()) {
            $ownerLabels = array_values(array_filter([
                $user?->name,
                $user?->buyer_name,
                $user?->email ? strtok((string) $user->email, '@') : null,
            ]));
            $query->where(function ($scope) use ($user, $ownerLabels): void {
                $scope->where('created_by_user_id', $user?->id);
                if ($ownerLabels !== []) {
                    $scope->orWhereIn('pic', $ownerLabels);
                }
            });
        }

        return view('procurement-document-trash', [
            'documentType' => 'SPPH',
            'documents' => $query->paginate(15),
            'indexRoute' => route('spph.index'),
            'restoreRouteName' => 'spph.restore',
            'forceDeleteRouteName' => 'spph.force-destroy',
            'canForceDelete' => (bool) $user?->canAccessOwnerCenter(),
        ]);
    }

    public function restore(Request $request, int $id)
    {
        $spph = Spph::onlyTrashed()->with('ppbjs:id,ppbj_no,spph_rfq_1')->findOrFail($id);
        $user = $request->user();

        if (! $this->canRecoverSpph($user, $spph)) {
            abort(403, 'Anda tidak memiliki akses untuk memulihkan SPPH ini.');
        }

        $conflict = $spph->ppbjs->first(fn (Ppbj $ppbj) => filled($ppbj->spph_rfq_1) && $ppbj->spph_rfq_1 !== $spph->nomor_spph);
        if ($conflict) {
            return response()->json([
                'message' => "SPPH belum dapat dipulihkan karena PR {$conflict->ppbj_no} sudah terhubung ke SPPH {$conflict->spph_rfq_1}.",
            ], 409);
        }

        DB::transaction(function () use ($spph, $user, $request): void {
            $spph->restore();
            $spph->forceFill(['archived_by_user_id' => null, 'archive_reason' => null])->save();
            \App\Models\ActivityLog::create([
                'user_id' => $user?->id,
                'model_type' => Spph::class,
                'model_id' => $spph->id,
                'action' => 'restored',
                'description' => 'SPPH dipulihkan: '.$spph->nomor_spph,
                'changes' => ['ip' => $request->ip()],
            ]);
            $this->invalidateSpphIndexCaches();
        }, 3);

        return response()->json(['ok' => true, 'message' => 'SPPH berhasil dipulihkan beserta seluruh relasi PR-nya.']);
    }

    public function forceDestroy(Request $request, int $id)
    {
        $user = $request->user();
        abort_unless($user?->canAccessOwnerCenter(), 403, 'Penghapusan permanen hanya tersedia untuk pemilik sistem.');

        $spph = Spph::onlyTrashed()->with('ppbjs')->findOrFail($id);
        $request->validate([
            'password' => ['required', 'string'],
            'confirmation' => ['required', 'string'],
            'acknowledge_downstream' => ['nullable', 'boolean'],
        ]);

        if (! Hash::check((string) $request->input('password'), (string) $user->password)) {
            return response()->json(['message' => 'Password pemilik sistem tidak sesuai.'], 422);
        }
        if (trim((string) $request->input('confirmation')) !== trim((string) $spph->nomor_spph)) {
            return response()->json(['message' => 'Konfirmasi harus sama persis dengan nomor SPPH.'], 422);
        }

        $downstream = $spph->ppbjs->filter(fn (Ppbj $ppbj) => filled($ppbj->awarding_sp));
        if ($downstream->isNotEmpty() && ! $request->boolean('acknowledge_downstream')) {
            return response()->json([
                'message' => 'SPPH sudah memiliki SP lanjutan. Centang konfirmasi dampak sebelum menghapus permanen.',
                'requires_acknowledgement' => true,
                'downstream_ppbj' => $downstream->pluck('ppbj_no')->values(),
            ], 409);
        }

        DB::transaction(function () use ($spph, $user, $request): void {
            $lockedPpbjs = Ppbj::where('spph_rfq_1', $spph->nomor_spph)->lockForUpdate()->get();
            foreach ($lockedPpbjs as $ppbj) {
                $ppbj->spph_rfq_1 = null;
                $ppbj->tgl_spph = null;
                if (in_array(trim((string) $ppbj->penyedia_eksternal), [$spph->nama_vendor, $spph->vendor_summary], true)) {
                    $ppbj->penyedia_eksternal = $this->activeSpVendorForPpbj($ppbj);
                }
                $ppbj->save();
            }

            \App\Models\ActivityLog::create([
                'user_id' => $user->id,
                'model_type' => Spph::class,
                'model_id' => $spph->id,
                'action' => 'force_deleted',
                'description' => 'SPPH dihapus permanen oleh pemilik sistem: '.$spph->nomor_spph,
                'changes' => [
                    'ip' => $request->ip(),
                    'snapshot' => $spph->getAttributes(),
                    'linked_ppbj' => $lockedPpbjs->pluck('ppbj_no')->all(),
                ],
            ]);

            $spph->forceDelete();
            $this->invalidateSpphIndexCaches();
        }, 3);

        return response()->json(['ok' => true, 'message' => 'SPPH telah dihapus permanen tanpa menghapus SP lanjutan.']);
    }

    private function invalidateSpphIndexCaches(): void
    {
        // Rotate hints after commit so another request cannot cache uncommitted state.
        DB::afterCommit(static function (): void {
            Cache::forget('spph:last_nomor');
            Cache::forever('spph:last_nomor:version', (string) Str::uuid());
            Cache::forget('spph:suggest');
            Cache::forget('vendor:usage-stats:spph-sp:v2');
            Cache::forever('spph:number-check:version', (string) Str::uuid());
        });
    }

    private function canRecoverSpph(?User $user, Spph $spph): bool
    {
        return (bool) ($user && (
            $user->canAccessOwnerCenter()
            || (int) $spph->created_by_user_id === (int) $user->id
            || $user->matchesOwnerLabel($spph->pic)
        ));
    }

    /** Prime canonical references together; unusual database collation matches keep the scalar fallback. */
    private function primeActiveSpVendors($records): void
    {
        $numbers = [];
        foreach ($records as $ppbj) {
            $number = trim((string) ($ppbj->awarding_sp ?? ''));
            $key = mb_strtolower($number);
            if ($number !== '' && ! array_key_exists($key, $this->activeSpVendorCache)) {
                // Preserve the first spelling, as the existing per-request cache does.
                $numbers[$key] ??= $number;
            }
        }

        foreach (array_chunk($numbers, 100, true) as $chunk) {
            $rows = Sp::query()->whereIn('nomor_sp', array_values($chunk))->get(['nomor_sp', 'nama_vendor']);
            if ($rows->isEmpty()) {
                // No reference matched under the database's own comparison rules.
                foreach ($chunk as $key => $number) {
                    $this->activeSpVendorCache[$key] = null;
                }
            } else {
                foreach ($rows as $row) {
                    $key = mb_strtolower(trim((string) $row->nomor_sp));
                    if (array_key_exists($key, $chunk)) {
                        $this->activeSpVendorCache[$key] = $row->nama_vendor;
                    }
                }
                // Leave unmatched spellings unresolved: the database may equate
                // accents or other characters that PHP case folding does not.
            }
        }
    }

    private function activeSpVendorForPpbj(Ppbj $ppbj): ?string
    {
        $spNo = trim((string) ($ppbj->awarding_sp ?? ''));

        if ($spNo === '') {
            return null;
        }

        $cacheKey = mb_strtolower($spNo);
        if (! array_key_exists($cacheKey, $this->activeSpVendorCache)) {
            $this->activeSpVendorCache[$cacheKey] = Sp::query()
                ->where('nomor_sp', $spNo)
                ->value('nama_vendor');
        }

        return $this->activeSpVendorCache[$cacheKey];
    }

    private function normalizePpbjSelection(Request $request): void
    {
        $numbers = collect($request->input('nomor_prs', []))
            ->map(fn ($number) => trim((string) $number))
            ->filter()
            ->unique()
            ->values();

        if ($numbers->isEmpty() && $request->input('nomor_pr_type') === 'ppbj' && $request->filled('nomor_pr')) {
            $numbers->push(trim((string) $request->input('nomor_pr')));
        }

        if ($request->input('nomor_pr_type') === 'ppbj') {
            $request->merge([
                'nomor_prs' => $numbers->all(),
                'nomor_pr' => $numbers->first(),
            ]);
        }
    }

    private function selectedPpbjNumbers(Request $request): array
    {
        if ($request->input('nomor_pr_type') !== 'ppbj') {
            return [];
        }

        return collect($request->input('nomor_prs', []))
            ->map(fn ($number) => trim((string) $number))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function lockSpphPpbjs(array $numbers)
    {
        $positions = array_flip($numbers);

        return Ppbj::whereIn('ppbj_no', $numbers)
            ->lockForUpdate()
            ->get()
            ->sortBy(fn (Ppbj $ppbj) => $positions[$ppbj->ppbj_no] ?? PHP_INT_MAX)
            ->values();
    }

    private function spphPpbjConflict(Request $request, array $numbers, $records, ?string $currentDocumentNumber = null)
    {
        if ($records->count() !== count($numbers)) {
            return $this->formError($request, 'nomor_prs', 'Salah satu nomor PPBJ tidak ditemukan. Muat ulang daftar lalu coba kembali.');
        }

        if ($cancelled = $records->first(fn (Ppbj $ppbj) => $ppbj->status === 'CANCELLED')) {
            return $this->formError($request, 'nomor_prs', "PPBJ \"{$cancelled->ppbj_no}\" sudah dibatalkan.");
        }

        $conflict = $records->first(fn (Ppbj $ppbj) => filled($ppbj->spph_rfq_1)
            && $ppbj->spph_rfq_1 !== $currentDocumentNumber);

        if ($conflict) {
            return $this->formError(
                $request,
                'nomor_prs',
                "PPBJ {$conflict->ppbj_no} sudah terhubung dengan SPPH {$conflict->spph_rfq_1}.",
                409,
                ['conflict' => true]
            );
        }

        return null;
    }

    private function syncSpphPpbjs(Spph $spph, $records): void
    {
        $pivot = [];
        $vendorName = $spph->vendor_summary;
        $this->primeActiveSpVendors($records);

        foreach ($records->values() as $index => $ppbj) {
            $ppbj->spph_rfq_1 = $spph->nomor_spph;
            $ppbj->tgl_spph = $spph->tanggal;
            $ppbj->penyedia_eksternal = filled($ppbj->awarding_sp)
                ? ($this->activeSpVendorForPpbj($ppbj) ?: $vendorName)
                : $vendorName;
            $ppbj->save();

            $pivot[$ppbj->id] = ['urutan' => $index + 1];
        }

        $spph->ppbjs()->sync($pivot);
    }

    // =========================================================
    // GET ITEMS (API for edit modal)
    // =========================================================
    public function getItems(Spph $spph)
    {
        return response()->json(
            $spph->items()
                ->select(['id', 'urutan', 'nama_barang', 'satuan', 'jumlah', 'tgl_pemenuhan'])
                ->orderBy('urutan')
                ->get()
                ->map(fn (SpphItem $item) => [
                    'id' => $item->id,
                    'urutan' => $item->urutan,
                    'nama_barang' => $this->sanitizeRichText($item->nama_barang),
                    'satuan' => $item->satuan,
                    'jumlah' => $item->jumlah,
                    'tgl_pemenuhan' => $item->tgl_pemenuhan
                        ? \Carbon\Carbon::parse($item->tgl_pemenuhan)->format('Y-m-d')
                        : null,
                ])
        )->header('Cache-Control', 'private, no-store');
    }

    // =========================================================
    // ADD VENDOR (legacy)
    // =========================================================
    public function addVendor(Request $request)
    {
        $request->validate(['nama_vendor' => 'required|string|max:255|unique:vendors,nama_vendor']);
        $vendor = Vendor::create(['nama_vendor' => trim($request->nama_vendor)]);

        return response()->json(['success' => true, 'vendor' => $vendor]);
    }

    // =========================================================
    // CETAK SPPH → WORD
    // =========================================================
    public function previewCetak(Request $request, Spph $spph)
    {
        $signer = $this->automaticPrintSigner($request, $spph);
        $vendorName = $this->resolvePrintVendorName($spph, $request->query('vendor'));
        $downloadUrl = route('spph.cetak', [
            'spph' => $spph,
            'vendor' => $vendorName,
            'penandatangan' => $signer['name'],
            'jabatan' => $signer['title'],
        ]);
        $printRequest = Request::create($request->path(), 'GET', [
            'vendor' => $vendorName,
            'penandatangan' => $signer['name'],
            'jabatan' => $signer['title'],
        ]);
        $printRequest->attributes->set('spph_print_selection:'.$spph->id, $signer);
        $preview = PrintPreviewFile::store(
            // Reuse the checked snapshot only within this one print operation.
            $this->cetakSpph($printRequest, $spph),
            $this->safeDownloadName('SPPH '.($spph->nomor_spph ?: $spph->id).' - '.$vendorName.'.docx')
        );

        return view('documents.print-preview', [
            'title' => 'Preview Cetak SPPH',
            'eyebrow' => 'PENOMORAN SPPH',
            'documentType' => strtoupper($preview['extension'] ?? 'docx'),
            'documentName' => $spph->nomor_spph ?: 'SPPH-'.$spph->id,
            'subtitle' => $spph->deskripsi_pengadaan ?: 'Surat Permintaan Penawaran Harga',
            'downloadUrl' => $preview['downloadUrl'],
            'previewFrameUrl' => $preview['previewFrameUrl'],
            'filename' => $preview['filename'],
            'backUrl' => route('spph.index'),
            'meta' => [
                'Nomor SPPH' => $spph->nomor_spph ?: '-',
                'Nomor PR/PPBJ' => $spph->linkedPpbjLabel(),
                'Vendor' => $vendorName ?: '-',
                'Dasar penandatangan' => $signer['basis_summary'],
                'Penandatangan' => ($signer['name'] ?? '-').' - '.($signer['title'] ?? '-'),
                'Mode pilihan' => $signer['signing_mode'] === 'manual' ? 'Manual — '.$signer['manual_reason'] : 'Otomatis sesuai nilai PR/PPBJ',
                'PIC' => $spph->pic ?: '-',
                'Link berlaku sampai' => $preview['expiresText'],
            ],
        ]);
    }

    public function previewCetakSemuaVendor(Request $request, Spph $spph)
    {
        $signer = $this->automaticPrintSigner($request, $spph);
        $vendorCount = count($spph->print_vendor_names);
        $downloadUrl = route('spph.cetak-semua-vendor', [
            'spph' => $spph,
            ...$signer['query'],
        ]);
        $preview = null;

        if ($vendorCount <= 1) {
            $printRequest = Request::create($request->path(), 'GET', [
                'penandatangan' => $signer['name'],
                'jabatan' => $signer['title'],
            ]);
            $printRequest->attributes->set('spph_print_selection:'.$spph->id, $signer);
            $preview = PrintPreviewFile::store(
                $this->cetakSemuaVendor($printRequest, $spph),
                $this->safeDownloadName('SPPH '.($spph->nomor_spph ?: $spph->id).' - Semua Vendor.docx')
            );
            $downloadUrl = $preview['downloadUrl'];
        }

        return view('documents.print-preview', [
            'title' => 'Preview Cetak Semua Vendor SPPH',
            'eyebrow' => 'PENOMORAN SPPH',
            'documentType' => $vendorCount > 1 ? 'ZIP' : strtoupper($preview['extension'] ?? 'docx'),
            'documentName' => $spph->nomor_spph ?: 'SPPH-'.$spph->id,
            'subtitle' => $vendorCount > 1
                ? 'Paket dokumen SPPH untuk '.$vendorCount.' vendor'
                : ($spph->deskripsi_pengadaan ?: 'Surat Permintaan Penawaran Harga'),
            'downloadUrl' => $downloadUrl,
            'previewFrameUrl' => $preview['previewFrameUrl'] ?? null,
            'filename' => $preview['filename'] ?? $this->safeDownloadName('SPPH '.($spph->nomor_spph ?: $spph->id).' - Semua Vendor.'.($vendorCount > 1 ? 'zip' : 'docx')),
            'backUrl' => route('spph.index'),
            'meta' => [
                'Nomor SPPH' => $spph->nomor_spph ?: '-',
                'Nomor PR/PPBJ' => $spph->linkedPpbjLabel(),
                'Jumlah Vendor' => $vendorCount.' vendor',
                'Mode pilihan' => $signer['signing_mode'] === 'manual' ? 'Manual — '.$signer['manual_reason'] : 'Otomatis sesuai nilai PR/PPBJ',
                'Dasar penandatangan' => $signer['basis_summary'],
                'Penandatangan' => ($signer['name'] ?? '-').' - '.($signer['title'] ?? '-'),
                'PIC' => $spph->pic ?: '-',
                'Link berlaku sampai' => $preview['expiresText'] ?? 'Dibuat saat download',
            ],
        ]);
    }

    public function cetakSpph(Request $request, Spph $spph)
    {
        $signer = $this->automaticPrintSigner($request, $spph);
        Settings::setOutputEscapingEnabled(true);
        $spph->load('items');
        $printVendorName = $this->resolvePrintVendorName($spph, $request->query('vendor'));
        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('Arial');
        $phpWord->setDefaultFontSize(9);
        $phpWord->setDefaultParagraphStyle(['spaceAfter' => 0, 'spaceBefore' => 0]);

        $pBoth = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.0, 'alignment' => 'both'];
        $p0 = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.0];
        $pC = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.0, 'alignment' => 'center'];
        $pTopInfo = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.15];
        $pTtd = ['spaceAfter' => 40, 'spaceBefore' => 0, 'lineHeight' => 1.18];

        $fn = ['size' => 9, 'name' => 'Arial'];
        $fb = ['size' => 9, 'name' => 'Arial', 'bold' => true];
        $fbu = ['size' => 9, 'name' => 'Arial', 'bold' => true, 'underline' => 'single'];
        $fsm = ['size' => 8, 'name' => 'Arial'];

        $noBdr = [
            'top' => ['borderSize' => 0, 'borderColor' => 'FFFFFF', 'space' => 0],
            'bottom' => ['borderSize' => 0, 'borderColor' => 'FFFFFF', 'space' => 0],
            'left' => ['borderSize' => 0, 'borderColor' => 'FFFFFF', 'space' => 0],
            'right' => ['borderSize' => 0, 'borderColor' => 'FFFFFF', 'space' => 0],
        ];
        $noBdrTbl = ['borderSize' => 0, 'borderColor' => 'FFFFFF', 'cellMargin' => [0, 60, 0, 60]];

        $section = $phpWord->addSection([
            'pageSizeW' => 11906,
            'pageSizeH' => 16838,
            'marginTop' => 1900,
            'marginBottom' => 2400,
            'marginLeft' => 1320,
            'marginRight' => 1320,
            'headerHeight' => 1440,
            'footerHeight' => 0,
        ]);

        try {
            $tgl = $spph->tanggal
                ? \Carbon\Carbon::parse($spph->tanggal)->locale('id')->translatedFormat('d F Y')
                : now()->locale('id')->translatedFormat('d F Y');
        } catch (\Throwable $e) {
            $tgl = now()->locale('id')->translatedFormat('d F Y');
        }

        // ── Nomor & Tanggal ──
        $t1 = $section->addTable($noBdrTbl);
        $t1->addRow();
        $t1->addCell(1458, ['borders' => $noBdr])->addText('Nomor SPPH', $fn, $pTopInfo);
        $t1->addCell(360, ['borders' => $noBdr])->addText(':', $fn, $pTopInfo);
        $t1->addCell(7758, ['borders' => $noBdr])->addText($spph->nomor_spph, $fn, $pTopInfo);
        $t1->addRow();
        $t1->addCell(1458, ['borders' => $noBdr])->addText('Tanggal', $fn, $pTopInfo);
        $t1->addCell(360, ['borders' => $noBdr])->addText(':', $fn, $pTopInfo);
        $t1->addCell(7758, ['borders' => $noBdr])->addText($tgl, $fn, $pTopInfo);

        $section->addTextBreak(1, $p0);

        $vendor = Vendor::where('nama_vendor', $printVendorName)->first();
        $alamat = ($vendor && $vendor->alamat) ? $vendor->alamat : '-';
        $telp = ($vendor && $vendor->telepon) ? $vendor->telepon : '-';
        $fax = ($vendor && $vendor->fax) ? $vendor->fax : '-';
        $email = ($vendor && $vendor->email) ? $vendor->email : '-';

        $section->addText('Kepada Yth,', $fn, $pBoth);
        $section->addText($printVendorName, $fb, $pBoth);
        foreach (explode("\n", $alamat) as $baris) {
            if (trim($baris)) {
                $section->addText(trim($baris), $fn, $pBoth);
            }
        }
        $section->addTextBreak(1, $p0);

        $t2 = $section->addTable($noBdrTbl);
        foreach ([['Telp', $telp], ['Fax.', $fax], ['Email', $email]] as [$label, $val]) {
            $t2->addRow();
            $t2->addCell(1098, ['borders' => $noBdr])->addText($label, $fn, $p0);
            $t2->addCell(360, ['borders' => $noBdr])->addText(':', $fn, $pC);
            $t2->addCell(8118, ['borders' => $noBdr])->addText($val, $fn, $pBoth);
            $t2->addCell(8118, ['borders' => $noBdr])->addText('', $fn, $p0);
        }

        $section->addTextBreak(1, $p0);
        $section->addText('Dengan Hormat,', $fn, $pBoth);
        $section->addTextBreak(1, $p0);

        $prRun = $section->addTextRun($pBoth);
        $prRun->addText('Perihal  : ', $fn);
        $prRun->addText('Surat Permintaan Penawaran Harga (SPPH) '.$spph->deskripsi_pengadaan, $fbu);

        $section->addTextBreak(1, $p0);
        $section->addText(
            'Bersama ini kami sampaikan Permintaan Penawaran Harga dari Perusahaan Saudara atas barang/pekerjaan yang akan kami adakan sebagaimana terinci dalam uraian barang/pekerjaan berikut:',
            $fn,
            $pBoth
        );
        $section->addTextBreak(1, $p0);

        $items = $spph->items;

        $tblStyle = ['borderSize' => 4, 'borderColor' => '000000', 'cellMargin' => [40, 60, 40, 60]];
        $vMid = ['valign' => 'center'];
        $pTblC = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.15, 'alignment' => 'center'];
        $pTblL = ['spaceAfter' => 0, 'spaceBefore' => 0, 'lineHeight' => 1.15, 'alignment' => 'left'];
        $hdrTbl = ['size' => 9, 'name' => 'Arial', 'bold' => true];
        $celTbl = ['size' => 9, 'name' => 'Arial'];
        $numTbl = ['size' => 9, 'name' => 'Arial', 'bold' => true];

        $tbl = $section->addTable($tblStyle);

        // Header Row
        $tbl->addRow();
        $tbl->addCell(558, $vMid)->addText('No.', $hdrTbl, $pTblC);
        $tbl->addCell(5374, $vMid)->addText('Nama Barang / Jasa', $hdrTbl, $pTblC);
        $tbl->addCell(992, $vMid)->addText('Satuan', $hdrTbl, $pTblC);
        $tbl->addCell(880, $vMid)->addText('Jumlah', $hdrTbl, $pTblC);
        $tbl->addCell(1772, $vMid)->addText('Tgl. Pemenuhan', $hdrTbl, $pTblC);

        // Data Rows
        if ($items->isEmpty()) {
            $tbl->addRow();
            $tbl->addCell(558, $vMid)->addText('1', $numTbl, $pTblC);
            $this->renderHtmlToCell($tbl->addCell(5374, $vMid), $spph->deskripsi_pengadaan, $pTblL);
            $tbl->addCell(992, $vMid)->addText('-', $celTbl, $pTblC);
            $tbl->addCell(880, $vMid)->addText('-', $celTbl, $pTblC);
            $tbl->addCell(1772, $vMid)->addText('-', $celTbl, $pTblC);
        } else {
            $no = 1;
            foreach ($items as $item) {
                $tbl->addRow();
                $tbl->addCell(558, $vMid)->addText((string) $no++, $numTbl, $pTblC);
                $this->renderHtmlToCell($tbl->addCell(5374, $vMid), $item->nama_barang, $pTblL);
                $tbl->addCell(992, $vMid)->addText($item->satuan ?? '-', $celTbl, $pTblC);
                $tbl->addCell(880, $vMid)->addText($item->jumlah ?? '-', $celTbl, $pTblC);
                try {
                    $tglPem = $item->tgl_pemenuhan
                        ? \Carbon\Carbon::parse($item->tgl_pemenuhan)->locale('id')->translatedFormat('d F Y')
                        : '-';
                } catch (\Throwable $e) {
                    $tglPem = '-';
                }
                $tbl->addCell(1772, $vMid)->addText($tglPem, $celTbl, $pTblC);
            }
        }

        $section->addTextBreak(1, $p0);
        $section->addText(
            'Untuk Kelancaran Proses Pengadaan, Kami harapkan Penawaran Harga Saudara dapat dibawa langsung dalam amplop tertutup sesuai dengan Penawaraan Harga yang terdapat dalam lampiran, oleh pejabat yang berwenang, untuk dilakukan Klarifikasi Teknis dan Negosiasi Harga di alamat :',
            $fn,
            $pBoth
        );
        $section->addTextBreak(1, $p0);
        $section->addTextRun($pBoth)->addText('PT. SUPERINTENDING COMPANY OF INDONESIA - Fungsi UMUM', $fb);
        $section->addTextRun($pBoth)->addText('JL. Jend. A. Yani No. 79 Pekanbaru', $fb);
        $section->addTextRun($pBoth)->addText('Telp: 0761-36042, 37759, 35681', $fb);
        $section->addTextBreak(1, $p0);

        $section->addText('Dengan Menyebutkan :', $fn, $pBoth);
        foreach ([
            '1. Masa berlaku dan Surat Penawaran Harga ditandatangani oleh pejabat yang berwenang',
            '2. Jangka Waktu Pemenuhan (sebutkan.......hari kerja/....... Minggu/dll)',
            '3. Penawaran Harga dalam Mata Uang Rupiah',
            '4. Pembayaran (60 hari kalender)',
            '5. Jangka Waktu Penawaran Harga (minimal 7 hari kerja)',
        ] as $klausul) {
            $section->addText($klausul, $fn, $pBoth);
        }

        $section->addTextBreak(1, $p0);
        $section->addText(
            'Apabila Saudara tidak sanggup/tidak menyampaikan penawaran harga tanpa memberikan konfirmasi tertulis sebanyak 3 (tiga) kali, maka Perusahaan Saudara tidak akan diikutsertakan pada pengadaan berikutnya.',
            $fn,
            $pBoth
        );

        $ttd = $section->addTable($noBdrTbl);
        $ttd->addRow();
        $ttd->addCell(4788, ['borders' => $noBdr])->addText('PT SUPERINTENDING COMPANY OF INDONESIA', $fb, $pTtd);
        for ($i = 0; $i < 6; $i++) {
            $ttd->addRow();
            $ttd->addCell(4788, ['borders' => $noBdr])->addText('', $fn, $p0);
        }
        $ttd->addRow();
        $ttd->addCell(4788, ['borders' => $noBdr])
            ->addText($signer['name'], ['size' => 9, 'name' => 'Arial', 'bold' => true, 'underline' => 'single'], $pTtd);
        $ttd->addRow();
        $ttd->addCell(4788, ['borders' => $noBdr])->addText($signer['title'], $fb, $pTtd);

        $section->addTextBreak(1, $p0);
        $section->addText('Catatan : *) Pilih yang digunakan', $fsm, $pBoth);

        // Nama file
        $cleanDesc = preg_replace('/[\r\n]+/', ' ', $spph->deskripsi_pengadaan);
        $cleanDesc = preg_replace('/[^A-Za-z0-9\s\-]/', '', $cleanDesc);
        $cleanDesc = trim(preg_replace('/\s+/', ' ', $cleanDesc));
        $shortDesc = strlen($cleanDesc) > 40 ? substr($cleanDesc, 0, 40) : $cleanDesc;
        $cleanVendor = preg_replace('/[^A-Za-z0-9\s\-]/', '', $printVendorName);
        $cleanVendor = trim(preg_replace('/\s+/', ' ', $cleanVendor));
        $shortVendor = $cleanVendor ? ' - '.(strlen($cleanVendor) > 30 ? substr($cleanVendor, 0, 30) : $cleanVendor) : '';
        $filename = 'Surat Permintaan Penawaran Harga '.$shortDesc.$shortVendor.'.docx';
        $tempPath = storage_path('app/spph_'.$spph->id.'_'.Str::random(8).'.docx');

        IOFactory::createWriter($phpWord, 'Word2007')->save($tempPath);

        $imagePath = public_path('images/kop-surat-sp.jpg');
        $imagePath2 = public_path('images/kop-surat-sp2.jpg');
        if (file_exists($imagePath)) {
            $this->injectHeaderWatermark(
                $tempPath,
                $imagePath,
                file_exists($imagePath2) ? $imagePath2 : null,
                1700,
                0,
                595.3,
                841.9
            );
        }

        return response()->download($tempPath, $filename)->deleteFileAfterSend(true);
    }

    public function cetakSemuaVendor(Request $request, Spph $spph)
    {
        $signer = $this->automaticPrintSigner($request, $spph);
        $spph->load('items');
        $vendors = $spph->print_vendor_names;

        if (count($vendors) <= 1) {
            return $this->cetakSpph($request, $spph);
        }

        $zipName = $this->safeDownloadName('SPPH '.$spph->nomor_spph.' - Semua Vendor.zip');
        $zipPath = storage_path('app/spph_all_'.$spph->id.'_'.Str::random(8).'.zip');

        if (! class_exists(ZipArchive::class)) {
            abort(500, 'Ekstensi ZIP belum aktif di server.');
        }

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Gagal membuat file ZIP SPPH.');
        }

        $tempFiles = [];
        foreach ($vendors as $vendorName) {
            $vendorRequest = Request::create($request->path(), 'GET', [
                'vendor' => $vendorName,
                'penandatangan' => $request->query('penandatangan'),
                'jabatan' => $request->query('jabatan'),
            ]);
            $vendorRequest->attributes->set('spph_print_selection:'.$spph->id, $signer);
            $response = $this->cetakSpph($vendorRequest, $spph);
            $filePath = $response->getFile()->getPathname();
            $entryName = $this->safeDownloadName('SPPH '.$spph->nomor_spph.' - '.$vendorName.'.docx');

            if (is_file($filePath)) {
                $zip->addFile($filePath, $entryName);
                $tempFiles[] = $filePath;
            }
        }

        $zip->close();

        foreach ($tempFiles as $filePath) {
            @unlink($filePath);
        }

        return response()->download($zipPath, $zipName)->deleteFileAfterSend(true);
    }

    // =========================================================
    // PRIVATE: Sanitize untuk XML 1.0 — buang karakter ilegal
    // =========================================================

    private function sanitizeXml(string $text): string
    {
        // Pastikan UTF-8 valid dulu
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $clean = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text);

        return ($clean !== null) ? $clean : $text;
    }

    // =========================================================
    // PRIVATE: Bersihkan HTML sebelum masuk parser Word
    // Hapus CSS yang tidak dikenal agar parser tidak tersedak
    // =========================================================
    private function prepareHtmlForWord(string $html): string
    {
        if ($html === '') {
            return '';
        }

        // 1. Normalize line endings
        $html = str_replace(["\r\n", "\r"], "\n", $html);

        // 2. Ganti &nbsp; dengan spasi biasa — PhpWord sering gagal parse entity ini
        $html = str_replace(['&nbsp;', "\xc2\xa0"], ' ', $html);

        // 3. Hapus zero-width dan karakter invisible lain
        $html = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{FEFF}]/u', '', $html) ?? $html;

        // 4. Pada atribut style: simpan hanya properti yang aman untuk Word
        $html = preg_replace_callback('/\sstyle="([^"]*)"/i', function ($m) {
            $kept = [];
            foreach (explode(';', $m[1]) as $prop) {
                $prop = trim($prop);
                if ($prop === '') {
                    continue;
                }
                // Hanya properti tipografi dasar
                if (preg_match('/^(font-weight|font-style|text-decoration|color|font-size|font-family|text-align)\s*:/i', $prop)) {
                    $kept[] = $prop;
                }
            }

            return $kept ? ' style="'.implode('; ', $kept).'"' : '';
        }, $html) ?? $html;

        // 5. Hapus atribut class, id, data-*, onclick, dll — tidak relevan untuk Word
        $html = preg_replace('/\s(class|id|data-[a-z\-]+|on[a-z]+)="[^"]*"/i', '', $html) ?? $html;

        // 6. Pastikan semua karakter valid untuk XML
        $html = $this->sanitizeXml($html);

        return $html;
    }

    private function isHtmlContent(string $text): bool
    {
        // Jika mengandung tag HTML yang umum, anggap HTML
        return (bool) preg_match('/<(b|strong|i|em|u|s|strike|del|sub|sup|span|font|div|p|br|ol|ul|li|h[1-6])\b[^>]*>/i', $text);
    }

    // =========================================================
    // PRIVATE: Render HTML ke sel tabel Word
    // Gunakan PhpWord\Shared\Html (built-in, battle-tested)
    // dengan fallback ke plain text apabila gagal
    // =========================================================

    private function renderPlainTextToCell($cell, string $text, array $paraStyle): void
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        foreach ($lines as $line) {
            $line = $this->sanitizeXml(trim($line));
            // Baris kosong tetap ditulis sebagai paragraf kosong (jaga spasi antar baris)
            $cell->addText($line !== '' ? $line : '', ['size' => 9, 'name' => 'Arial'], $paraStyle);
        }
    }

    private function renderHtmlToCell($cell, string $html, array $paraStyle): void
    {
        $html = trim($html);
        if ($html === '' || trim(strip_tags($html)) === '') {
            return;
        }

        // Plain text (tanpa tag HTML) → render per baris (paling aman & cepat)
        if (! $this->isHtmlContent($html)) {
            $this->renderPlainTextToCell($cell, $html, $paraStyle);

            return;
        }

        // HTML → renderer manual (DOM). loadHTML tidak melempar dan
        // penulisan hanya via addText, sehingga aman dari kegagalan parsial.
        try {
            $this->renderHtmlManual($cell, $this->prepareHtmlForWord($html), $paraStyle);

            return;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('renderHtmlToCell: '.$e->getMessage());
        }

        // Safety net (sangat jarang tercapai): jatuhkan ke plain text
        $plain = $this->sanitizeXml(
            trim(strip_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')))
        );
        if ($plain !== '') {
            $this->renderPlainTextToCell($cell, $plain, $paraStyle);
        }
    }

    // =========================================================
    // PRIVATE: Manual HTML → Word (fallback sederhana)
    // Support: b/strong, i/em, u, s, br, p, div, ul/ol/li
    // List ul/ol dirender sebagai LIST ASLI Word (bisa diedit di Word)
    // =========================================================
    private function renderHtmlManual($cell, string $html, array $paraStyle): void
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="__root__">'
            .$html.'</div></body></html>');
        libxml_clear_errors();

        $root = null;
        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body) {
            foreach ($body->childNodes as $c) {
                if ($c instanceof \DOMElement && $c->getAttribute('id') === '__root__') {
                    $root = $c;
                    break;
                }
            }
        }
        if (! $root) {
            return;
        }

        $baseFn = ['size' => 9, 'name' => 'Arial'];
        $lines = $this->htmlToLines($root, $baseFn, null);

        foreach ($lines as $line) {
            $ps = $paraStyle;
            if (! empty($line['align'])) {
                $ps = array_merge($ps, ['alignment' => $line['align']]);
            }

            $parts = $line['parts'];
            $prefix = $line['prefix'] ?? '';
            $listType = $line['list'] ?? null; // 'ul' | 'ol' | null

            if (empty($parts) && $prefix === '' && $listType === null) {
                continue;
            }

            // ── List item: paragraf dengan hanging indent + marker manual ──
            // (meniru tampilan editor: bullet/nomor menjorok, baris ke-2+ sejajar teks)
            if ($listType !== null) {
                $marker = ($prefix !== '') ? $prefix : '•';
                // left 320 twip (~0.22"), hanging 220 → marker di kiri, teks rata.
                // Tanpa tab (tab tidak andal utk teks tanpa spasi); pakai spasi tetap.
                $lps = array_merge($ps, [
                    'indentation' => ['left' => 320, 'hanging' => 220],
                ]);
                $run = $cell->addTextRun($lps);
                // marker + 1 spasi non-breaking agar marker & teks selalu menempel rapi
                $run->addText($marker.' ', $baseFn);
                foreach ($parts as $p) {
                    if ($p['text'] !== '') {
                        $run->addText($p['text'], $p['fs']);
                    }
                }

                continue;
            }

            // ── Paragraf biasa ──
            if (empty($parts)) {
                $cell->addText($prefix, $baseFn, $ps);
            } elseif (count($parts) === 1 && $prefix === '') {
                $cell->addText($parts[0]['text'], $parts[0]['fs'], $ps);
            } else {
                $run = $cell->addTextRun($ps);
                if ($prefix !== '') {
                    $run->addText($prefix, $baseFn);
                }
                foreach ($parts as $p) {
                    if ($p['text'] !== '') {
                        $run->addText($p['text'], $p['fs']);
                    }
                }
            }
        }
    }

    private function htmlToLines(\DOMNode $node, array $fs, ?string $align): array
    {
        $blockTags = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'blockquote'];
        $lines = [];
        $cur = ['prefix' => '', 'parts' => [], 'align' => $align, 'list' => null];

        $flush = function () use (&$lines, &$cur, $align) {
            if (! empty($cur['parts']) || $cur['prefix'] !== '' || $cur['list'] !== null) {
                $lines[] = $cur;
            }
            $cur = ['prefix' => '', 'parts' => [], 'align' => $align, 'list' => null];
        };

        foreach ($node->childNodes as $child) {
            // Text node
            if ($child->nodeType === XML_TEXT_NODE) {
                $t = $this->sanitizeXml($child->textContent);
                if ($t !== '') {
                    $cur['parts'][] = ['text' => $t, 'fs' => $fs];
                }

                continue;
            }
            if (! ($child instanceof \DOMElement)) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            // <br> → pindah baris
            if ($tag === 'br') {
                $flush();

                continue;
            }

            // <ul>/<ol> → tiap <li> jadi list item (paragraf indent + marker)
            if ($tag === 'ul' || $tag === 'ol') {
                $flush();
                $listType = ($tag === 'ol') ? 'ol' : 'ul';
                $counter = 1;
                foreach ($child->childNodes as $li) {
                    if (! ($li instanceof \DOMElement) || strtolower($li->nodeName) !== 'li') {
                        continue;
                    }
                    $la = $this->rtAlign($li);
                    $liAlign = $la ? $this->normalizeAlign($la) : $align;
                    $marker = ($listType === 'ol') ? ($counter++.'.') : '•';
                    $liLines = $this->htmlToLines($li, $fs, $liAlign);
                    if (empty($liLines)) {
                        $lines[] = ['prefix' => $marker, 'parts' => [], 'align' => $liAlign, 'list' => $listType];
                    } else {
                        // baris pertama jadi list item; sisanya paragraf lanjutan
                        $liLines[0]['list'] = $listType;
                        $liLines[0]['prefix'] = $marker;
                        foreach ($liLines as $ll) {
                            $lines[] = $ll;
                        }
                    }
                }

                continue;
            }

            // Block lain (div, p, h*, li, blockquote) → rekursi jadi baris-baris sendiri
            if (in_array($tag, $blockTags)) {
                $flush();
                $ba = $this->rtAlign($child);
                $blkAlign = $ba ? $this->normalizeAlign($ba) : $align;
                foreach ($this->htmlToLines($child, $fs, $blkAlign) as $cl) {
                    $lines[] = $cl;
                }

                continue;
            }

            // Inline (b, i, u, s, span, font, a, sub, sup, ...) → gabung ke baris berjalan
            $cf = $this->rtFont($fs, $child);
            $inlineLines = $this->htmlToLines($child, $cf, $cur['align']);
            if (count($inlineLines) <= 1) {
                if (! empty($inlineLines)) {
                    foreach ($inlineLines[0]['parts'] as $p) {
                        $cur['parts'][] = $p;
                    }
                }
            } else {
                // jarang: inline berisi block — baris pertama gabung, sisanya baris baru
                foreach ($inlineLines[0]['parts'] as $p) {
                    $cur['parts'][] = $p;
                }
                $flush();
                for ($i = 1; $i < count($inlineLines); $i++) {
                    $lines[] = $inlineLines[$i];
                }
            }
        }

        $flush();

        return $lines;
    }

    // =========================================================
    // PRIVATE: Merge font style dari tag HTML
    // =========================================================
    private function rtFont(array $base, \DOMElement $node): array
    {
        $s = $base;
        $tag = strtolower($node->nodeName);

        if (in_array($tag, ['b', 'strong'])) {
            $s['bold'] = true;
        }
        if (in_array($tag, ['i', 'em'])) {
            $s['italic'] = true;
        }
        if ($tag === 'u') {
            $s['underline'] = 'single';
        }
        if (in_array($tag, ['s', 'strike', 'del'])) {
            $s['strikethrough'] = true;
        }
        if ($tag === 'sub') {
            $s['subscript'] = true;
        }
        if ($tag === 'sup') {
            $s['superscript'] = true;
        }

        if ($tag === 'font') {
            $f = $node->getAttribute('face');
            if ($f) {
                $s['name'] = $f;
            }
            $c = $node->getAttribute('color');
            if ($c) {
                $s['color'] = $this->expandHexColor(ltrim($c, '#'));
            }
            $z = $node->getAttribute('size');
            if ($z) {
                $map = [1 => 8, 2 => 10, 3 => 12, 4 => 14, 5 => 18, 6 => 24, 7 => 36];
                $s['size'] = $map[(int) $z] ?? 12;
            }
        }

        $css = $node->getAttribute('style');
        if ($css !== '') {
            if (preg_match('/font-family\s*:\s*([^;]+)/i', $css, $m)) {
                $s['name'] = trim(str_replace(["'", '"'], '', $m[1]));
            }

            if (preg_match('/font-size\s*:\s*(\d+(?:\.\d+)?)\s*(px|pt|em|rem)?/i', $css, $m)) {
                $v = (float) $m[1];
                $u = strtolower($m[2] ?? 'px');
                $s['size'] = match ($u) {
                    'pt' => (int) round($v),
                    'em', 'rem' => (int) round($v * 12),
                    default => (int) round($v * 0.75),
                };
            }

            if (preg_match('/(?:^|;)\s*color\s*:\s*(#[0-9a-fA-F]{3,6})/i', $css, $m)) {
                $s['color'] = $this->expandHexColor(ltrim($m[1], '#'));
            }

            if (preg_match('/color\s*:\s*rgb\s*\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/i', $css, $m)) {
                $s['color'] = sprintf('%02X%02X%02X', $m[1], $m[2], $m[3]);
            }

            if (preg_match('/font-weight\s*:\s*(bold|[6-9]\d{2})/i', $css)) {
                $s['bold'] = true;
            }
            if (preg_match('/font-style\s*:\s*italic/i', $css)) {
                $s['italic'] = true;
            }

            if (preg_match('/text-decoration\s*:\s*([^;]+)/i', $css, $m)) {
                $d = strtolower($m[1]);
                if (str_contains($d, 'underline')) {
                    $s['underline'] = 'single';
                }
                if (str_contains($d, 'line-through')) {
                    $s['strikethrough'] = true;
                }
            }
        }

        return $s;
    }

    // =========================================================
    // PRIVATE: Parse alignment dari DOMElement
    // =========================================================
    private function rtAlign(\DOMElement $node): ?string
    {
        $css = $node->getAttribute('style');
        if ($css && preg_match('/text-align\s*:\s*(left|center|right|justify)/i', $css, $m)) {
            return strtolower($m[1]);
        }

        $a = $node->getAttribute('align');
        if ($a && in_array(strtolower($a), ['left', 'center', 'right', 'justify'])) {
            return strtolower($a);
        }

        return null;
    }

    private function normalizeAlign(string $align): string
    {
        return match (strtolower($align)) {
            'center' => 'center',
            'right' => 'right',
            'justify' => 'both',
            default => 'left',
        };
    }

    private function expandHexColor(string $hex): string
    {
        $hex = strtoupper(ltrim($hex, '#'));
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        return $hex;
    }

    // =========================================================
    // PRIVATE: Inject kop surat sebagai header Word
    // =========================================================
    private function injectHeaderWatermark(
        string $docxPath,
        string $imagePath,
        ?string $imagePath2 = null,
        int $headerHeightTwips = 1440,
        float $logoShiftPt = -8,
        float $shapeWidthPt = 595.2,
        float $shapeHeightPt = 841.9
    ): void {
        if (! file_exists($docxPath) || filesize($docxPath) === 0) {
            return;
        }
        if (! file_exists($imagePath)) {
            return;
        }
        if (filesize($imagePath) > 2 * 1024 * 1024) {
            return;
        }

        // ── Kerja di file temp, bukan file asli langsung ──
        $tempPath = $docxPath.'.tmp_'.uniqid();
        if (! copy($docxPath, $tempPath)) {
            return;
        }

        $zip = new ZipArchive;
        if ($zip->open($tempPath, ZipArchive::CREATE) !== true) {
            @unlink($tempPath);

            return;
        }

        $ext = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION)) ?: 'jpg';
        $mediaName = 'kop_surat.'.$ext;

        // ── Builder XML header dengan namespace LENGKAP ──
        $makeHeader = function (string $rId, string $shapeId) use ($logoShiftPt, $shapeWidthPt, $shapeHeightPt): string {
            $style = implode(';', [
                'position:absolute',
                'margin-left:0',
                'margin-top:'.$logoShiftPt.'pt',
                'width:'.$shapeWidthPt.'pt',
                'height:'.$shapeHeightPt.'pt',
                'z-index:-251657216',
                'mso-position-horizontal:left',
                'mso-position-horizontal-relative:page',
                'mso-position-vertical:top',
                'mso-position-vertical-relative:page',
            ]);

            return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:hdr xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas"
       xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"
       xmlns:o="urn:schemas-microsoft-com:office:office"
       xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
       xmlns:v="urn:schemas-microsoft-com:vml"
       xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
       xmlns:w10="urn:schemas-microsoft-com:office:word"
       xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"
       xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
       mc:Ignorable="w14">
  <w:p>
    <w:pPr>
      <w:pStyle w:val="Header"/>
      <w:spacing w:before="0" w:after="0"/>
    </w:pPr>
    <w:r>
      <w:rPr><w:noProof/></w:rPr>
      <w:pict>
        <v:shapetype id="_x0000_t75" coordsize="21600,21600" o:spt="75"
            o:preferrelative="f" path="m@4@5l@4@11@9@11@9@5xe" filled="f" stroked="f">
          <v:stroke joinstyle="miter"/>
          <v:formulas>
            <v:f eqn="if lineDrawn pixelLineWidth 0"/>
            <v:f eqn="sum @0 1 0"/>
            <v:f eqn="sum 0 0 @1"/>
            <v:f eqn="prod @2 1 2"/>
            <v:f eqn="prod @3 21600 pixelWidth"/>
            <v:f eqn="prod @3 21600 pixelHeight"/>
            <v:f eqn="sum @0 0 1"/>
            <v:f eqn="prod @6 1 2"/>
            <v:f eqn="prod @7 21600 pixelWidth"/>
            <v:f eqn="sum @8 21600 0"/>
            <v:f eqn="prod @7 21600 pixelHeight"/>
            <v:f eqn="sum @10 21600 0"/>
          </v:formulas>
          <v:path o:extrusionok="f" gradientshapeok="t" o:connecttype="rect"/>
          <o:lock v:ext="edit" aspectratio="f"/>
        </v:shapetype>
        <v:shape id="{$shapeId}" type="#_x0000_t75" style="{$style}" o:allowincell="f">
          <v:stroke on="f"/>
          <v:fill on="f"/>
          <v:imagedata r:id="{$rId}" o:title="kop"/>
        </v:shape>
      </w:pict>
    </w:r>
  </w:p>
</w:hdr>
XML;
        };

        $makeRels = fn (string $target) => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1"'
            .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            .' Target="media/'.$target.'"/>'
            .'</Relationships>';

        $success = false;

        try {
            // ── 1. Tambah gambar ──
            $imgData = file_get_contents($imagePath);
            if ($imgData === false) {
                throw new \RuntimeException('Cannot read image');
            }

            // Hapus dulu kalau sudah ada (cegah duplikat entry di ZIP)
            $zip->deleteName('word/media/'.$mediaName);
            $zip->addFromString('word/media/'.$mediaName, $imgData);

            // ── 2. Setup gambar halaman 2 ──
            $hasPage2 = $imagePath2 && file_exists($imagePath2)
                && filesize($imagePath2) > 0
                && filesize($imagePath2) <= 2 * 1024 * 1024;
            $ext2 = $hasPage2 ? (strtolower(pathinfo($imagePath2, PATHINFO_EXTENSION)) ?: 'jpg') : $ext;
            $mediaName2 = $hasPage2 ? ('kop_surat2.'.$ext2) : $mediaName;

            if ($hasPage2) {
                $img2 = file_get_contents($imagePath2);
                if ($img2 !== false) {
                    $zip->deleteName('word/media/'.$mediaName2);
                    $zip->addFromString('word/media/'.$mediaName2, $img2);
                } else {
                    $hasPage2 = false;
                    $mediaName2 = $mediaName;
                    $ext2 = $ext;
                }
            }

            // ── 3. Tambah header XML ──
            $zip->deleteName('word/header1.xml');
            $zip->deleteName('word/header2.xml');
            $zip->deleteName('word/_rels/header1.xml.rels');
            $zip->deleteName('word/_rels/header2.xml.rels');

            $zip->addFromString('word/header1.xml', $makeHeader('rId1', 'KopH1'));
            $zip->addFromString('word/header2.xml', $makeHeader('rId1', 'KopH2'));
            $zip->addFromString('word/_rels/header1.xml.rels', $makeRels($mediaName));
            $zip->addFromString('word/_rels/header2.xml.rels', $makeRels($mediaName2));

            // ── 4. Patch document.xml.rels ──
            $docRelsPath = 'word/_rels/document.xml.rels';
            $docRels = $zip->getFromName($docRelsPath);
            if ($docRels === false) {
                throw new \RuntimeException('Cannot read document.xml.rels');
            }

            preg_match_all('/Id="rId(\d+)"/', $docRels, $m);
            $maxNum = empty($m[1]) ? 0 : (int) max($m[1]);

            // Ambil rId existing kalau header sudah pernah di-inject
            if (preg_match('/Id="(rId\d+)"[^>]+Target="header1\.xml"/', $docRels, $mx)) {
                $rIdFirst = $mx[1];
            } else {
                $rIdFirst = 'rId'.($maxNum + 1);
                $maxNum++;
            }

            if (preg_match('/Id="(rId\d+)"[^>]+Target="header2\.xml"/', $docRels, $mx)) {
                $rIdDefault = $mx[1];
            } else {
                $rIdDefault = 'rId'.($maxNum + 1);
            }

            // Hapus entry header lama kalau ada, tambah ulang
            $docRels = preg_replace('/<Relationship[^>]+Target="header[12]\.xml"[^>]*\/>\s*/i', '', $docRels);
            $newRelEntries =
                '<Relationship Id="'.$rIdFirst.'"'
                .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header"'
                .' Target="header1.xml"/>'
                .'<Relationship Id="'.$rIdDefault.'"'
                .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header"'
                .' Target="header2.xml"/>';
            $docRels = str_replace('</Relationships>', $newRelEntries.'</Relationships>', $docRels);
            $zip->addFromString($docRelsPath, $docRels);

            // ── 5. Patch document.xml ──
            $docXml = $zip->getFromName('word/document.xml');
            if ($docXml === false || $docXml === '') {
                throw new \RuntimeException('Cannot read document.xml');
            }

            // Pastikan namespace r ada di root
            if (strpos($docXml, 'xmlns:r=') === false) {
                $docXml = preg_replace(
                    '/(<w:document\b[^>]*)(>)/s',
                    '$1 xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"$2',
                    $docXml,
                    1
                );
            }

            // ── Patch sectPr terakhir saja ──
            // Strategi: ambil posisi </w:sectPr> terakhir, lalu ambil konten sectPr-nya,
            // hapus headerReference & titlePg lama kalau ada, sisipkan yang baru
            $lastEnd = strrpos($docXml, '</w:sectPr>');
            if ($lastEnd === false) {
                throw new \RuntimeException('No </w:sectPr> found');
            }

            // Cari <w:sectPr yang matching (cari dari awal hingga $lastEnd)
            $sectPrStart = strrpos(substr($docXml, 0, $lastEnd), '<w:sectPr');
            if ($sectPrStart === false) {
                throw new \RuntimeException('No <w:sectPr found');
            }

            $beforeSectPr = substr($docXml, 0, $sectPrStart);
            $sectPrFull = substr($docXml, $sectPrStart, ($lastEnd + strlen('</w:sectPr>')) - $sectPrStart);
            $afterSectPr = substr($docXml, $lastEnd + strlen('</w:sectPr>'));

            // Hapus headerReference & titlePg lama dari sectPr ini
            $sectPrFull = preg_replace('/<w:headerReference\b[^>]*\/>\s*/i', '', $sectPrFull);
            $sectPrFull = preg_replace('/<w:footerReference\b[^>]*\/>\s*/i', '', $sectPrFull); // jangan hapus footer ref
            $sectPrFull = preg_replace('/<w:titlePg\/>\s*/i', '', $sectPrFull);
            $sectPrFull = preg_replace('/<w:headerHeight\b[^>]*\/>\s*/i', '', $sectPrFull);

            // Sisipkan elemen baru di awal isi sectPr (setelah tag pembuka)
            // Urutan OOXML: headerReference → pgSz → pgMar → headerHeight → ...
            $headerRefs =
                '<w:headerReference w:type="first"   r:id="'.$rIdFirst.'"/>'
                .'<w:headerReference w:type="default" r:id="'.$rIdDefault.'"/>'
                .'<w:headerReference w:type="even"    r:id="'.$rIdDefault.'"/>'
                .'<w:titlePg/>'
                .'<w:headerHeight w:w="'.$headerHeightTwips.'" w:type="dxa"/>';

            // Insert setelah opening tag <w:sectPr ...>
            $sectPrFull = preg_replace(
                '/(<w:sectPr\b[^>]*>)/s',
                '$1'.$headerRefs,
                $sectPrFull,
                1
            );

            $docXml = $beforeSectPr.$sectPrFull.$afterSectPr;
            $zip->addFromString('word/document.xml', $docXml);

            // ── 6. Patch [Content_Types].xml ──
            $ct = $zip->getFromName('[Content_Types].xml');
            if ($ct !== false) {
                $ctNew = $ct;

                // Hapus override header lama, tambah ulang
                $ctNew = preg_replace('/<Override[^>]+PartName="\/word\/header[12]\.xml"[^>]*\/>\s*/i', '', $ctNew);

                foreach (array_unique([$ext, $ext2]) as $e) {
                    if (strpos($ctNew, 'Extension="'.$e.'"') === false) {
                        $mime = ($e === 'png') ? 'image/png' : 'image/jpeg';
                        $ctNew = str_replace(
                            '</Types>',
                            '<Default Extension="'.$e.'" ContentType="'.$mime.'"/></Types>',
                            $ctNew
                        );
                    }
                }

                $hdrCT = 'application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml';
                $ctNew = str_replace(
                    '</Types>',
                    '<Override PartName="/word/header1.xml" ContentType="'.$hdrCT.'"/>'
                    .'<Override PartName="/word/header2.xml" ContentType="'.$hdrCT.'"/>'
                    .'</Types>',
                    $ctNew
                );

                $zip->addFromString('[Content_Types].xml', $ctNew);
            }

            $success = true;

        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('injectHeaderWatermark: '.$e->getMessage());
        }

        // ── Tutup ZIP ──
        $closed = $zip->close();

        if (
            $success && $closed && file_exists($tempPath) && filesize($tempPath) > 500
            && $this->isDocxXmlValid($tempPath)
        ) {
            // Ganti file asli hanya kalau temp valid
            if (! rename($tempPath, $docxPath)) {
                copy($tempPath, $docxPath);
                @unlink($tempPath);
            }
        } else {
            // Inject gagal — hapus temp, file asli (tanpa kop) tetap terpakai
            @unlink($tempPath);
        }
    }

    // =========================================================
    // PRIVATE: Pastikan semua bagian XML dalam .docx well-formed
    // =========================================================
    private function isDocxXmlValid(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }

        $ok = true;
        $prev = libxml_use_internal_errors(true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (substr($name, -4) === '.xml' || substr($name, -5) === '.rels') {
                $xml = $zip->getFromName($name);
                $dom = new \DOMDocument;
                if ($xml === false || ! $dom->loadXML($xml)) {
                    $ok = false;
                    break;
                }
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $zip->close();

        return $ok;
    }

    // =========================================================
    // PRIVATE: Sync items (delete + re-insert)
    // =========================================================
    private function syncItems(Spph $spph, array $items): void
    {
        $spph->items()->delete();
        $urutan = 1;
        foreach ($items as $item) {
            $raw = $item['nama_barang'] ?? '';
            $nama = $this->sanitizeRichText($raw);
            if (! trim(strip_tags($nama))) {
                continue;
            }
            SpphItem::create([
                'spph_id' => $spph->id,
                'urutan' => $urutan++,
                'nama_barang' => $nama,
                'satuan' => $item['satuan'] ?? null,
                'jumlah' => $item['jumlah'] ?? null,
                'tgl_pemenuhan' => ! empty($item['tgl_pemenuhan']) ? $item['tgl_pemenuhan'] : null,
            ]);
        }
    }

    private function sanitizeRichText(string $html): string
    {
        $allowed = '<b><strong><i><em><u><s><strike><del><sub><sup><span><font><div><p><br><ol><ul><li>';
        $clean = strip_tags($html, $allowed);

        // Formatting tags stay available, but attributes/event handlers do not.
        return (string) preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $clean);
    }

    private function resolveVendorNames(Request $request): array
    {
        $names = collect($request->input('vendor_names', []))
            ->merge([$request->input('nama_vendor')])
            ->when($request->filled('vendor_baru'), fn ($collection) => $collection->push($request->input('vendor_baru')))
            ->flatMap(fn ($vendor) => is_string($vendor) ? explode('|', $vendor) : [$vendor])
            ->map(fn ($vendor) => trim((string) $vendor))
            ->reject(fn ($vendor) => $vendor === '' || $vendor === '__tambah__')
            ->unique(fn ($vendor) => mb_strtolower($vendor))
            ->values();

        if ($names->isEmpty()) {
            throw ValidationException::withMessages([
                'nama_vendor' => 'Minimal pilih satu vendor.',
            ]);
        }

        $names->each(function (string $vendorName) {
            try {
                Vendor::firstOrCreate(['nama_vendor' => $vendorName]);
            } catch (QueryException $e) {
                if (! Vendor::where('nama_vendor', $vendorName)->exists()) {
                    throw $e;
                }
            }
        });

        Cache::forget('vendors:active');

        return $names->all();
    }

    private function vendorUsageStats(): array
    {
        return Cache::remember('vendor:usage-stats:spph-sp:v2', 3600, function () {
            $stats = [];

            $ensure = function (string $vendor) use (&$stats): string {
                $key = $this->vendorUsageKey($vendor);

                if (! isset($stats[$key])) {
                    $stats[$key] = [
                        'name' => trim($vendor),
                        'spph_count' => 0,
                        'sp_count' => 0,
                        'total_count' => 0,
                        'last_used_at' => null,
                        'last_used_label' => '-',
                        'last_document' => null,
                        'status' => 'baru',
                        'hint' => 'Vendor belum tercatat di SPPH/SP. Cocok untuk opsi baru, tetap cek kelengkapan profil vendor.',
                    ];
                }

                return $key;
            };

            $touchLastUsed = function (string $key, ?Carbon $date, ?string $document) use (&$stats): void {
                if (! $date) {
                    return;
                }

                $current = $stats[$key]['last_used_at']
                    ? Carbon::parse($stats[$key]['last_used_at'])
                    : null;

                if (! $current || $date->greaterThan($current)) {
                    $stats[$key]['last_used_at'] = $date->toDateString();
                    $stats[$key]['last_used_label'] = $date->locale('id')->translatedFormat('d M Y');
                    $stats[$key]['last_document'] = $document;
                }
            };

            Spph::select(['id', 'nomor_spph', 'tanggal', 'nama_vendor', 'vendor_names'])
                ->chunkById(500, function ($spphs) use (&$stats, $ensure, $touchLastUsed) {
                    $spphs->each(function (Spph $spph) use (&$stats, $ensure, $touchLastUsed) {
                        $date = $spph->tanggal ? Carbon::parse($spph->tanggal) : null;
                        $seen = [];

                        foreach ($spph->print_vendor_names as $vendor) {
                            $key = $ensure($vendor);
                            if (isset($seen[$key])) {
                                continue;
                            }
                            $seen[$key] = true;
                            $stats[$key]['spph_count']++;
                            $touchLastUsed($key, $date, $spph->nomor_spph);
                        }
                    });
                });

            Sp::select(['id', 'nomor_sp', 'tanggal_sp', 'nama_vendor'])
                ->whereNotNull('nama_vendor')
                ->chunkById(500, function ($sps) use (&$stats, $ensure, $touchLastUsed) {
                    $sps->each(function (Sp $sp) use (&$stats, $ensure, $touchLastUsed) {
                        $vendor = trim((string) $sp->nama_vendor);
                        if ($vendor === '') {
                            return;
                        }

                        $key = $ensure($vendor);
                        $stats[$key]['sp_count']++;
                        $touchLastUsed($key, $sp->tanggal_sp ? Carbon::parse($sp->tanggal_sp) : null, $sp->nomor_sp);
                    });
                });

            foreach ($stats as &$row) {
                $row['total_count'] = (int) $row['spph_count'] + (int) $row['sp_count'];

                if ($row['total_count'] >= 10) {
                    $row['status'] = 'sering';
                    $row['hint'] = 'Vendor sangat sering tercatat. Bagus untuk historis, tapi tetap pertimbangkan rotasi/benchmark saat audit.';
                } elseif ($row['total_count'] >= 5) {
                    $row['status'] = 'cukup-sering';
                    $row['hint'] = 'Vendor cukup sering dipakai. Aman, namun cocok dicek ulang kewajaran harga dan kelengkapan dokumen.';
                } elseif ($row['total_count'] > 0) {
                    $row['status'] = 'normal';
                    $row['hint'] = 'Vendor pernah tercatat dan historinya masih wajar.';
                }
            }
            unset($row);

            return $stats;
        });
    }

    private function vendorUsageKey(string $vendor): string
    {
        return Str::of($vendor)
            ->trim()
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->toString();
    }

    private function applyVendorFilter($query, string $vendor)
    {
        $vendor = trim($vendor);
        $jsonVendor = json_encode($vendor, JSON_UNESCAPED_UNICODE);
        $likeJsonVendor = '%'.addcslashes((string) $jsonVendor, '\\%_').'%';

        return $query->where(function ($q) use ($vendor, $likeJsonVendor) {
            $q->where('nama_vendor', $vendor)
                ->orWhere('vendor_names', 'LIKE', $likeJsonVendor);
        });
    }

    private function resolvePrintVendorName(Spph $spph, ?string $requestedVendor): string
    {
        $vendors = $spph->print_vendor_names;
        if ($requestedVendor) {
            $match = collect($vendors)->first(fn ($vendor) => mb_strtolower($vendor) === mb_strtolower(trim($requestedVendor)));
            if ($match) {
                return $match;
            }
        }

        return $vendors[0] ?? $spph->nama_vendor;
    }

    private function safeDownloadName(string $name): string
    {
        $name = preg_replace('/[^\pL\pN\s\.\-_]+/u', ' ', $name);
        $name = trim(preg_replace('/\s+/', ' ', (string) $name));

        return $name !== '' ? $name : 'download';
    }

    // =========================================================
    // PRIVATE: Extract sequence number
    // =========================================================
    private function extractSeq(string $nomor): ?int
    {
        if (preg_match('/^(\d+)\/PKU-/', $nomor, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/\/(\d+)$/', $nomor, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    // =========================================================
    // PRIVATE: Build suggestions nomor berikutnya
    // =========================================================
    private function periodFromDate(?string $date): array
    {
        try {
            $carbon = $date ? \Carbon\Carbon::parse($date) : now();
        } catch (\Throwable) {
            $carbon = now();
        }

        $romans = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        return [(int) $carbon->year, $romans[((int) $carbon->month) - 1]];
    }

    private function numberPeriodFromNomor(string $nomor, string $documentType): ?array
    {
        $documentType = preg_quote($documentType, '/');

        if (! preg_match('/^\d+\/PKU-([IVXLCDM]+)\/'.$documentType.'\/(\d{4})$/i', trim($nomor), $matches)) {
            return null;
        }

        return [
            'roman' => strtoupper($matches[1]),
            'year' => (int) $matches[2],
        ];
    }

    private function numberPeriodWarning(string $nomor, ?string $date, string $documentType): ?string
    {
        $numberPeriod = $this->numberPeriodFromNomor($nomor, $documentType);

        if (! $numberPeriod || ! $date) {
            return null;
        }

        [$year, $roman] = $this->periodFromDate($date);

        if ($numberPeriod['roman'] !== $roman || $numberPeriod['year'] !== $year) {
            return "Bulan/tahun nomor harus mengikuti tanggal dokumen: PKU-{$roman}/{$documentType}/{$year}.";
        }

        return null;
    }

    private function normalizeNumberPeriod(string $nomor, ?string $date, string $documentType): string
    {
        $numberPeriod = $this->numberPeriodFromNomor($nomor, $documentType);

        if (! $numberPeriod || ! $date) {
            return trim($nomor);
        }

        [$year, $roman] = $this->periodFromDate($date);

        return preg_replace(
            '/^(\d+\/PKU-)([IVXLCDM]+)(\/'.preg_quote($documentType, '/').'\/)(\d{4})$/i',
            '${1}'.$roman.'${3}'.$year,
            trim($nomor)
        );
    }

    private function validateNumberPeriod(string $nomor, ?string $date, string $documentType, string $field): void
    {
        $warning = $this->numberPeriodWarning($nomor, $date, $documentType);

        if ($warning) {
            throw ValidationException::withMessages([$field => $warning]);
        }
    }

    private function formError(Request $request, string $field, string $message, int $status = 422, array $extra = [])
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'message' => $message,
                'errors' => [
                    $field => [$message],
                ],
            ], $extra), $status);
        }

        return back()->withErrors([$field => $message])->withInput();
    }

    private function formSuccess(Request $request, string $redirectUrl, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirect' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)->with('success', $message);
    }

    private function nextAvailableSequence(?int $excludeId = null, ?int $year = null): int
    {
        $year ??= now()->year;

        $usedSequences = Spph::withTrashed()
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->where('nomor_spph', 'like', "%/SPPH/{$year}")
            ->orderBy('sequence_number')
            ->pluck('sequence_number')
            ->map(fn ($seq) => (int) $seq)
            ->filter(fn ($seq) => $seq > 0)
            ->unique()
            ->values();

        return $this->nextSequenceFromActiveRun($usedSequences);
    }

    private function nextSequenceFromActiveRun($usedSequences): int
    {
        $usedSequences = collect($usedSequences)->sort()->unique()->values();

        if ($usedSequences->isEmpty()) {
            return 1;
        }

        $runs = [];
        $start = (int) $usedSequences->first();
        $end = $start;

        foreach ($usedSequences->slice(1) as $seq) {
            $seq = (int) $seq;

            if ($seq === $end + 1) {
                $end = $seq;

                continue;
            }

            $runs[] = ['start' => $start, 'end' => $end, 'length' => $end - $start + 1];
            $start = $end = $seq;
        }

        $runs[] = ['start' => $start, 'end' => $end, 'length' => $end - $start + 1];

        $activeIndex = count($runs) - 1;
        $lastRun = $runs[$activeIndex];

        if ($activeIndex > 0 && $lastRun['length'] <= 25) {
            for ($i = $activeIndex - 1; $i >= 0; $i--) {
                if ($runs[$i]['length'] >= 2 || $i === 0) {
                    $activeIndex = $i;
                    break;
                }
            }
        }

        return $runs[$activeIndex]['end'] + 1;
    }

    private function replaceSequenceInNumber(string $nomor, int $seq): string
    {
        $formattedSeq = str_pad((string) $seq, 3, '0', STR_PAD_LEFT);

        return preg_replace('/^\d+/', $formattedSeq, trim($nomor)) ?: trim($nomor);
    }

    // =========================================================
    // PRIVATE: Build suggestions nomor berikutnya
    // =========================================================
    private function buildSuggestions(string $last, int $year, string $roman): array
    {
        $sugg = [];

        if (preg_match('/^(\d+)\/PKU-([A-Z]+)\/SPPH\/(\d+)$/', $last, $m)) {
            $next = (int) $m[1] + 1;
            $sugg[] = sprintf('%03d/PKU-%s/SPPH/%d', $next, $roman, $year);
            $sugg[] = sprintf('PBR/SPPH/%s/%04d', substr($year, -2), $next);
        } elseif (preg_match('/^PBR\/SPPH\/\d+\/(\d+)$/', $last, $m)) {
            $next = (int) $m[1] + 1;
            $sugg[] = sprintf('PBR/SPPH/%s/%04d', substr($year, -2), $next);
            $sugg[] = sprintf('%03d/PKU-%s/SPPH/%d', $next, $roman, $year);
        } else {
            $sugg[] = sprintf('%03d/PKU-%s/SPPH/%d', 1, $roman, $year);
        }

        return $sugg;
    }
}
