@extends(request()->attributes->get('office_hologram') ? 'virtual-office.hologram-layout' : 'layouts.app')

@section('title', 'Approval PR (Umum)')

@section('content')
    @php
        $isHologram = request()->attributes->get('office_hologram');
        $filterUrl = $isHologram ? route('virtual-office.hologram', ['tool' => 'approval']) : route('approval.pr.index');
        $frame = request()->query('office_frame');
        $frameParams = $isHologram && is_scalar($frame) && preg_match('/^\d{1,12}$/D', (string) $frame) ? ['office_frame' => $frame] : [];
        $filterParams = array_filter($filters, fn ($value) => $value !== '');
        $advancedActive = $filters['portofolio'] !== '' || $filters['dari'] !== '' || $filters['sampai'] !== '' || $filters['submission'] !== '' || $filters['nilai_min'] !== '' || $filters['nilai_max'] !== '';
        $clearUrl = function (array $keys) use ($filterUrl, $filterParams, $frameParams) {
            $params = array_diff_key($filterParams, array_flip($keys)) + $frameParams;
            return $filterUrl.($params ? '?'.http_build_query($params) : '');
        };
    @endphp
    {{-- HEADER --}}
    <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white flex items-center gap-2">
                <span class="text-3xl">✅</span>
                Approval Penerimaan PR
            </h1>
            <p class="text-sm text-gray-600 dark:text-gray-400 mt-1">
                Konfirmasi penerimaan PR oleh Department Umum
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('approval.pr.export.excel', $filterParams) }}"
                class="inline-flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm font-bold text-emerald-700 shadow-sm transition hover:-translate-y-0.5 hover:bg-emerald-100 hover:shadow-md dark:border-emerald-700/70 dark:bg-emerald-900/25 dark:text-emerald-300 dark:hover:bg-emerald-900/40">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2h-5.586a1 1 0 01-.707-.293l-1.414-1.414A1 1 0 0010.586 2H5a2 2 0 00-2 2v14a2 2 0 002 2z" />
                </svg>
                Export Excel
            </a>
            <a href="{{ route('approval.pr.export.pdf', $filterParams) }}"
                class="inline-flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm font-bold text-rose-700 shadow-sm transition hover:-translate-y-0.5 hover:bg-rose-100 hover:shadow-md dark:border-rose-700/70 dark:bg-rose-900/25 dark:text-rose-300 dark:hover:bg-rose-900/40">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3M7 3h6l4 4v10a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2z" />
                </svg>
                Export PDF
            </a>
        </div>
    </div>

    {{-- ALERTS --}}
    @if(session('success'))
        <div id="alert-success"
            class="mb-4 p-4 rounded-xl bg-green-50 dark:bg-green-900/20 text-green-800 dark:text-green-200 border-l-4 border-green-500 flex items-start gap-3 animate-slide-in-right">
            <svg class="w-6 h-6 flex-shrink-0 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
            <div class="flex-1">
                <p class="font-semibold">Berhasil!</p>
                <p class="text-sm mt-1">{{ session('success') }}</p>
            </div>
            <button onclick="this.closest('#alert-success').remove()" class="text-green-500 hover:text-green-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>
    @endif

    @if(session('warning'))
        <div id="alert-warning"
            class="mb-4 p-4 rounded-xl bg-yellow-50 dark:bg-yellow-900/20 text-yellow-800 dark:text-yellow-200 border-l-4 border-yellow-500 flex items-start gap-3 animate-slide-in-right">
            <svg class="w-6 h-6 flex-shrink-0 text-yellow-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
                </path>
            </svg>
            <div class="flex-1">
                <p class="font-semibold">Peringatan!</p>
                <p class="text-sm mt-1">{{ session('warning') }}</p>
            </div>
            <button onclick="this.closest('#alert-warning').remove()" class="text-yellow-500 hover:text-yellow-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>
    @endif

    @if(session('error'))
        <div id="alert-error"
            class="mb-4 p-4 rounded-xl bg-red-50 dark:bg-red-900/20 text-red-800 dark:text-red-200 border-l-4 border-red-500 flex items-start gap-3 animate-slide-in-right">
            <svg class="w-6 h-6 flex-shrink-0 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                    d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
            <div class="flex-1">
                <p class="font-semibold">Error!</p>
                <p class="text-sm mt-1">{{ session('error') }}</p>
            </div>
            <button onclick="this.closest('#alert-error').remove()" class="text-red-500 hover:text-red-700">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>
    @endif

    @include('components.procurement-year', ['yearUrl' => $filterUrl, 'yearParams' => $frameParams, 'procurementYear' => $filters['tahun']])

    {{-- FILTER FORM --}}
    <form method="GET" action="{{ $filterUrl }}" id="approvalFilters"
        class="bg-white dark:bg-gray-900 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800 p-5 mb-6">
        @foreach($frameParams as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="tahun" value="{{ $filters['tahun'] }}">
        @if($errors->any())
            <div role="alert" class="mb-4 p-4 rounded-xl bg-red-50 dark:bg-red-900/20 text-red-800 dark:text-red-200">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label for="approvalSearch"
                    class="block text-xs font-semibold dark:bg-gray-900 text-gray-700 dark:text-gray-300 mb-2 uppercase tracking-wide">
                    🔍 Cari Approval PR
                </label>
                <input type="text" name="q" id="approvalSearch" placeholder="Nomor PR, pengadaan, pengaju, email, catatan..." value="{{ $filters['q'] }}"
                    maxlength="160" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" aria-describedby="approvalSearchHelp"
                    class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl
                                                   bg-white dark:bg-gray-900 text-gray-900 dark:text-white
                                                   placeholder-gray-400 dark:placeholder-gray-600
                                                   focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-all">
            </div>

            <div class="dark:bg-gray-900">
                <label for="approvalStatus" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2 uppercase tracking-wide">
                    📊 Status
                </label>
                <select name="status" id="approvalStatus"
                    class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl
                                                   bg-white dark:bg-gray-900 text-gray-900 dark:text-white
                                                   focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent transition-all">
                    <option value="ALL" @selected($filters['status'] === 'ALL')>Semua status</option>
                    <option value="PENDING" @selected($filters['status'] === 'PENDING')>⏳ Menunggu approval</option>
                    <option value="APPROVED" @selected($filters['status'] === 'APPROVED')>✓ Sudah disetujui</option>
                    <option value="REJECTED" @selected($filters['status'] === 'REJECTED')>✗ Ditolak</option>
                </select>
            </div>

            <div class="flex items-end gap-3">
                <button type="submit"
                    class="flex-1 px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-xl
                                                   shadow-md hover:shadow-lg transition-all duration-200 flex items-center justify-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z">
                        </path>
                    </svg>
                    Terapkan Filter
                </button>
                <a href="{{ $filterUrl.'?'.http_build_query($frameParams + ['tahun' => $filters['tahun']]) }}" title="Hapus filter dalam tahun yang dipilih"
                    class="px-5 py-2.5 bg-gray-200 dark:bg-gray-800 text-gray-700 dark:text-gray-300 font-semibold rounded-xl
                                                   hover:bg-gray-300 dark:hover:bg-gray-700 transition-all duration-200 flex items-center justify-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15">
                        </path>
                    </svg>
                    Reset Filter
                </a>
            </div>
        </div>
        <p id="approvalSearchHelp" class="text-xs text-gray-600 dark:text-gray-300 mt-3">
            Cari nomor PR, tujuan pengadaan, portofolio, nama/email pengaju, petugas pemroses, atau catatan penolakan/pengajuan ulang.
            Gabungkan kata, misalnya <strong>kursi Atika</strong> atau <strong>inspeksi CON</strong>; urutan kata bebas.
        </p>
        <details class="mt-4" @if($advancedActive) open @endif>
            <summary class="text-sm font-semibold text-gray-700 dark:text-gray-300 cursor-pointer">Filter lanjutan · portofolio, waktu pengajuan, jenis pengajuan, dan nilai PR</summary>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
                <div>
                    <label for="approvalPortfolio" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Portofolio</label>
                    <select name="portofolio" id="approvalPortfolio" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                        <option value="">Semua portofolio</option>
                        @foreach($portofolios as $portfolio)<option value="{{ $portfolio }}" @selected($filters['portofolio'] === $portfolio)>{{ $portfolio }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="approvalFrom" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Diajukan mulai</label>
                    <input type="date" id="approvalFrom" name="dari" value="{{ $filters['dari'] }}" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                </div>
                <div>
                    <label for="approvalUntil" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Diajukan sampai</label>
                    <input type="date" id="approvalUntil" name="sampai" value="{{ $filters['sampai'] }}" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                </div>
                <div>
                    <label for="approvalSubmission" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Jenis pengajuan</label>
                    <select name="submission" id="approvalSubmission" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                        <option value="">Semua pengajuan</option>
                        <option value="first" @selected($filters['submission'] === 'first')>Pengajuan pertama</option>
                        <option value="resubmit" @selected($filters['submission'] === 'resubmit')>Pengajuan ulang</option>
                    </select>
                </div>
                <div>
                    <label for="approvalValueMin" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Nilai PR minimum (Rp)</label>
                    <input type="number" id="approvalValueMin" name="nilai_min" min="0" max="9999999999999999.99" step="0.01" value="{{ $filters['nilai_min'] }}" placeholder="Contoh: 1000000" aria-describedby="approvalValueHelp" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                </div>
                <div>
                    <label for="approvalValueMax" class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-2">Nilai PR maksimum (Rp)</label>
                    <input type="number" id="approvalValueMax" name="nilai_max" min="0" max="9999999999999999.99" step="0.01" value="{{ $filters['nilai_max'] }}" placeholder="Contoh: 50000000" aria-describedby="approvalValueHelp" class="w-full px-4 py-2.5 border border-gray-300 dark:border-gray-700 rounded-xl bg-white dark:bg-gray-900 text-gray-900 dark:text-white">
                </div>
            </div>
            <p id="approvalValueHelp" class="text-xs text-gray-600 dark:text-gray-300 mt-3">Isi nominal tanpa pemisah ribuan. Boleh isi salah satu batas; isi keduanya dengan nominal yang sama untuk mencari nilai tepat.</p>
        </details>
        <p class="text-xs text-gray-600 dark:text-gray-300 mt-3">Pencarian berjalan setelah Enter atau Terapkan Filter. Export mengikuti filter yang sudah diterapkan. Reset kembali ke status menunggu approval.</p>
        <div class="flex flex-wrap items-center gap-2 mt-3 text-xs">
            <span class="px-3 py-1.5 rounded-lg bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400">{{ \App\Support\ApprovalPrFilters::statusLabel($filters['status']) }}</span>
            @foreach(['q' => 'Pencarian', 'portofolio' => 'Portofolio', 'submission' => 'Jenis'] as $key => $label)
                @if($filters[$key] !== '')
                    <a href="{{ $clearUrl([$key]) }}" aria-label="Hapus filter {{ $label }}" class="px-3 py-1.5 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300">
                        {{ $label }}: {{ $key === 'submission' ? ($filters[$key] === 'first' ? 'Pertama' : 'Pengajuan ulang') : $filters[$key] }} ×
                    </a>
                @endif
            @endforeach
            @if($filters['dari'] !== '' || $filters['sampai'] !== '')
                <a href="{{ $clearUrl(['dari', 'sampai']) }}" aria-label="Hapus filter waktu pengajuan" class="px-3 py-1.5 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300">Diajukan: {{ $filters['dari'] ?: 'Awal' }} – {{ $filters['sampai'] ?: 'Sekarang' }} ×</a>
            @endif
            @foreach(['nilai_min' => 'Nilai PR minimum', 'nilai_max' => 'Nilai PR maksimum'] as $key => $label)
                @if($filters[$key] !== '')
                    <a href="{{ $clearUrl([$key]) }}" aria-label="Hapus filter {{ $label }}" class="px-3 py-1.5 rounded-lg bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300">{{ $label }}: Rp {{ number_format((float) $filters[$key], 2, ',', '.') }} ×</a>
                @endif
            @endforeach
        </div>
    </form>

    {{-- TABLE --}}
    <div class="bg-white dark:bg-gray-900 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-gray-900">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-300">
                Menampilkan
                <span class="font-bold text-blue-600 dark:text-blue-400">{{ $rows->firstItem() ?? 0 }}</span>
                -
                <span class="font-bold text-blue-600 dark:text-blue-400">{{ $rows->lastItem() ?? 0 }}</span>
                dari
                <span class="font-bold text-blue-600 dark:text-blue-400">{{ $rows->total() }}</span>
                data
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full w-full">
                <thead class="bg-gray-50 border dark:bg-gray-900">
                    <tr>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Nomor PR</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Tujuan Pengadaan</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Nilai PR</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Diajukan Oleh</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Waktu Request</th>
                        <th
                            class="px-6 py-4 text-center text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Status</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Diproses Oleh</th>
                        <th
                            class="px-6 py-4 text-left text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Waktu Proses</th>
                        <th
                            class="px-6 py-4 text-center text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                            Aksi</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                    @forelse($rows as $row)
                        @php
                            $isResubmit = !is_null($row->previous_rejection_id);
                            $previousRejection = $isResubmit ? $row->previousRejection : null;
                            $nilaiPrRaw = $row->torpr?->jumlah_pr;
                            $nilaiPrFormatted = filled($nilaiPrRaw) && (float) $nilaiPrRaw > 0
                                ? 'Rp ' . number_format((float) $nilaiPrRaw, 0, ',', '.')
                                : '—';
                            $prDetailJson = json_encode([
                                'id' => $row->id,
                                'nomor_pr' => $row->torpr->nomor_pr ?? '-',
                                'tujuan_pengadaan' => $row->torpr->tujuan_pengadaan ?? '-',
                                'nilai_pr' => $nilaiPrFormatted,
                                'keterangan' => $row->torpr->keterangan ?? '-',
                                'requested_name' => $row->requested_name ?? '-',
                                'requested_at' => $row->requested_at?->format('d M Y H:i') ?? '-',
                                'status' => $row->status,
                                'approved_by' => $row->status === 'APPROVED' && $row->approvedBy ? $row->approvedBy->name : null,
                                'approved_at' => $row->status === 'APPROVED' ? ($row->approved_at?->format('d M Y H:i') ?? null) : null,
                                'rejected_by' => $row->status === 'REJECTED' && $row->rejectedBy ? $row->rejectedBy->name : null,
                                'rejected_at' => $row->status === 'REJECTED' ? ($row->rejected_at?->format('d M Y H:i') ?? null) : null,
                                'rejected_reason' => $row->rejected_reason ?? null,
                            ]);
                        @endphp

                        <tr
                            class="hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors {{ $isResubmit ? 'bg-amber-50 dark:bg-amber-900/10' : '' }}">
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center gap-2">
                                    @if($isResubmit)
                                        <span
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 dark:bg-amber-900/30 text-amber-800 dark:text-amber-300 text-xs font-bold">
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                            </svg>
                                            RESUBMIT
                                        </span>
                                    @endif
                                    <span class="font-mono font-bold text-gray-900 dark:text-white">
                                        {{ $row->torpr->nomor_pr ?? '—' }}
                                    </span>
                                </div>
                            </td>

                            <td class="px-6 py-4">
                                <p class="text-sm text-gray-900 dark:text-gray-100 line-clamp-2 mb-2">
                                    {{ $row->torpr->tujuan_pengadaan ?? '—' }}
                                </p>
                                @if($row->torpr?->portofolio)
                                    <p class="text-xs text-gray-600 dark:text-gray-300 mb-2">Portofolio: {{ $row->torpr->portofolio }}</p>
                                @endif
                                <button type="button"
                                    class="btn-detail-pr inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400 text-xs font-semibold hover:bg-blue-100 dark:hover:bg-blue-900/40 transition-all duration-200 border border-blue-200 dark:border-blue-800"
                                    data-pr-detail="{{ $prDetailJson }}">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z">
                                        </path>
                                    </svg>
                                    Lihat Detail
                                </button>
                            </td>

                            <td class="px-6 py-4 whitespace-nowrap">
                                <div
                                    class="inline-flex flex-col gap-1 px-3 py-2 rounded-xl bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800/70">
                                    <span class="text-[10px] font-black uppercase tracking-wider text-emerald-700 dark:text-emerald-300">
                                        Harga / Nilai
                                    </span>
                                    <span class="font-bold text-sm text-emerald-900 dark:text-emerald-100">
                                        {{ $nilaiPrFormatted }}
                                    </span>
                                </div>
                            </td>

                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center gap-2">
                                    <div
                                        class="w-8 h-8 rounded-full bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center">
                                        <svg class="w-4 h-4 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <p class="text-sm font-semibold text-gray-900 dark:text-white">
                                            {{ $row->requested_name ?? '—' }}</p>
                                        <p class="text-xs text-gray-500 dark:text-gray-500">
                                            @if($row->requestedBy)
                                                {{ $row->requestedBy->name }}
                                            @else
                                                Operasional
                                            @endif
                                        </p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    {{ $row->requested_at?->format('d M Y H:i') ?? '—' }}
                                </div>
                            </td>

                            <td class="py-4 text-center w-1 whitespace-nowrap">
                                @if($row->status === 'PENDING')
                                    <span
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-yellow-500 text-white">⏳
                                        PENDING</span>
                                @elseif($row->status === 'APPROVED')
                                    <span
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-green-600 text-white">✓
                                        APPROVED</span>
                                @elseif($row->status === 'REJECTED')
                                    <span
                                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold bg-red-600 text-white">✗
                                        REJECTED</span>
                                @endif
                            </td>

                            <td class="px-6 py-4 whitespace-nowrap">
                                @if($row->status === 'APPROVED' && $row->approvedBy)
                                    <div class="flex items-center gap-2">
                                        <div
                                            class="w-8 h-8 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center">
                                            <svg class="w-4 h-4 text-green-600 dark:text-green-400" fill="none"
                                                stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M5 13l4 4L19 7"></path>
                                            </svg>
                                        </div>
                                        <span
                                            class="text-sm font-medium text-green-700 dark:text-green-400">{{ $row->approvedBy->name }}</span>
                                    </div>
                                @elseif($row->status === 'REJECTED' && $row->rejectedBy)
                                    <div class="flex items-center gap-2">
                                        <div
                                            class="w-8 h-8 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center">
                                            <svg class="w-4 h-4 text-red-600 dark:text-red-400" fill="none" stroke="currentColor"
                                                viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M6 18L18 6M6 6l12 12"></path>
                                            </svg>
                                        </div>
                                        <span
                                            class="text-sm font-medium text-red-700 dark:text-red-400">{{ $row->rejectedBy->name }}</span>
                                    </div>
                                @else
                                    <span class="text-sm text-gray-400 dark:text-gray-600">—</span>
                                @endif
                            </td>

                            <td class="px-6 py-4 whitespace-nowrap">
                                @if($row->status === 'APPROVED')
                                    <div class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                        {{ $row->approved_at?->format('d M Y H:i') ?? '—' }}
                                    </div>
                                @elseif($row->status === 'REJECTED')
                                    <div class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                        {{ $row->rejected_at?->format('d M Y H:i') ?? '—' }}
                                    </div>
                                @else
                                    <span class="text-sm text-gray-400 dark:text-gray-600">—</span>
                                @endif
                            </td>

                            <td class="px-6 py-4 text-center">
                                @if($row->status === 'PENDING')
                                    <div class="inline-flex gap-2">
                                        <button onclick="approveReceipt({{ $row->id }})"
                                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-green-600 hover:bg-green-700 text-white text-xs font-bold shadow-md hover:shadow-lg transition-all duration-200">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M5 13l4 4L19 7"></path>
                                            </svg>
                                            Setujui
                                        </button>
                                        <button onclick="rejectReceipt({{ $row->id }})"
                                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-bold shadow-md hover:shadow-lg transition-all duration-200">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M6 18L18 6M6 6l12 12"></path>
                                            </svg>
                                            Tolak
                                        </button>
                                    </div>
                                @else
                                    <span class="text-xs text-gray-500 dark:text-gray-600 italic">Sudah diproses</span>
                                @endif
                            </td>
                        </tr>

                        {{-- RESUBMIT HISTORY ROW --}}
                        @if($isResubmit && $previousRejection)
                            <tr
                                class="bg-gradient-to-r from-amber-50 via-orange-50 to-amber-50 dark:from-amber-900/20 dark:via-orange-900/20 dark:to-amber-900/20 border-t-2 border-amber-300 dark:border-amber-700">
                                <td colspan="9" class="px-6 py-5">
                                    <div class="space-y-4">
                                        <div class="flex items-center gap-3 mb-3">
                                            <div
                                                class="w-10 h-10 rounded-xl bg-amber-600 flex items-center justify-center shadow-lg">
                                                <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                            </div>
                                            <div>
                                                <h4 class="text-lg font-bold text-amber-900 dark:text-amber-200">📋 History Resubmit
                                                    - PR Ini Pernah Ditolak</h4>
                                                <p class="text-sm text-amber-700 dark:text-amber-400">Review kembali alasan
                                                    penolakan sebelumnya dan perbaikan yang sudah dilakukan</p>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                            <div
                                                class="bg-red-50 dark:bg-red-900/20 border-2 border-red-300 dark:border-red-800 rounded-xl p-4">
                                                <div class="flex items-start gap-3 mb-3">
                                                    <div
                                                        class="w-8 h-8 rounded-lg bg-red-600 flex items-center justify-center flex-shrink-0">
                                                        <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M6 18L18 6M6 6l12 12"></path>
                                                        </svg>
                                                    </div>
                                                    <div class="flex-1">
                                                        <p class="text-sm font-bold text-red-900 dark:text-red-200 mb-1">❌ Alasan
                                                            Penolakan Sebelumnya:</p>
                                                        <p class="text-sm text-red-800 dark:text-red-300 leading-relaxed">
                                                            {{ $previousRejection->rejected_reason ?? 'Tidak ada alasan yang tercatat' }}
                                                        </p>
                                                    </div>
                                                </div>
                                                <div
                                                    class="mt-3 pt-3 border-t border-red-300 dark:border-red-800 text-xs text-red-700 dark:text-red-400">
                                                    <div class="flex items-center gap-2 mb-1">
                                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z">
                                                            </path>
                                                        </svg>
                                                        <strong>Ditolak oleh:</strong>
                                                        {{ $previousRejection->rejectedBy->name ?? 'Unknown' }}
                                                    </div>
                                                    <div class="flex items-center gap-2">
                                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                                        </svg>
                                                        <strong>Waktu:</strong>
                                                        {{ $previousRejection->rejected_at?->format('d M Y H:i') ?? '—' }}
                                                    </div>
                                                </div>
                                            </div>
                                            <div
                                                class="bg-green-50 dark:bg-green-900/20 border-2 border-green-300 dark:border-green-800 rounded-xl p-4">
                                                <div class="flex items-start gap-3 mb-3">
                                                    <div
                                                        class="w-8 h-8 rounded-lg bg-green-600 flex items-center justify-center flex-shrink-0">
                                                        <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                                        </svg>
                                                    </div>
                                                    <div class="flex-1">
                                                        <p class="text-sm font-bold text-green-900 dark:text-green-200 mb-1">✅
                                                            Perbaikan yang Sudah Dilakukan:</p>
                                                        <p class="text-sm text-green-800 dark:text-green-300 leading-relaxed">
                                                            {{ $row->resubmit_notes ?? 'Tidak ada catatan perbaikan' }}</p>
                                                    </div>
                                                </div>
                                                <div
                                                    class="mt-3 pt-3 border-t border-green-300 dark:border-green-800 text-xs text-green-700 dark:text-green-400">
                                                    <div class="flex items-center gap-2 mb-1">
                                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z">
                                                            </path>
                                                        </svg>
                                                        <strong>Diajukan ulang oleh:</strong> {{ $row->requested_name }}
                                                    </div>
                                                    <div class="flex items-center gap-2">
                                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                                        </svg>
                                                        <strong>Waktu resubmit:</strong>
                                                        {{ $row->requested_at?->format('d M Y H:i') ?? '—' }}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div
                                            class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg p-3">
                                            <div class="flex items-start gap-2">
                                                <svg class="w-5 h-5 text-blue-600 dark:text-blue-400 flex-shrink-0 mt-0.5"
                                                    fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                                <div class="text-xs text-blue-800 dark:text-blue-300">
                                                    <p class="font-semibold mb-1">💡 Tips Review Resubmit:</p>
                                                    <ul class="space-y-0.5 ml-4 list-disc">
                                                        <li>Bandingkan alasan penolakan dengan perbaikan yang dilakukan</li>
                                                        <li>Pastikan semua poin penolakan sudah ditangani</li>
                                                        <li>Jika masih kurang, boleh reject lagi dengan alasan yang lebih spesifik
                                                        </li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif

                        @if($row->status === 'REJECTED' && $row->rejected_reason && !$isResubmit)
                            <tr class="bg-red-50 dark:bg-red-900/10">
                                <td colspan="9" class="px-6 py-4">
                                    <div class="flex items-start gap-3 border-l-4 border-red-500 pl-4">
                                        <svg class="w-5 h-5 text-red-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
                                            </path>
                                        </svg>
                                        <div class="flex-1">
                                            <p class="text-sm font-bold text-red-800 dark:text-red-300 mb-1">Alasan Penolakan:</p>
                                            <p class="text-sm text-red-700 dark:text-red-400">{{ $row->rejected_reason }}</p>
                                            <p class="text-xs text-red-600 dark:text-red-500 mt-2">
                                                <strong>Ditolak oleh:</strong> {{ $row->rejectedBy->name ?? 'Unknown' }} •
                                                <strong>Waktu:</strong> {{ $row->rejected_at?->format('d M Y H:i') ?? '—' }}
                                            </p>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="9" class="px-6 py-16 text-center">
                                <div class="flex flex-col items-center gap-3">
                                    <svg class="w-16 h-16 text-gray-300 dark:text-gray-700" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                                        </path>
                                    </svg>
                                    <p class="text-lg font-bold text-gray-700 dark:text-gray-300">{{ $filters['tahun'] === 'all' ? 'Tidak ada PR yang cocok' : 'Tidak ada pengajuan yang cocok untuk '.$filters['tahun'] }}</p>
                                    <p class="text-sm text-gray-500 dark:text-gray-600">Coba kata lain, pilih semua status, atau kurangi filter.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-6">{{ $rows->links() }}</div>
@endsection

@push('scripts')
    <script>
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        document.addEventListener('click', function (e) {
            const btn = e.target.closest('.btn-detail-pr');
            if (!btn) return;

            const data = JSON.parse(btn.dataset.prDetail);

            const nomorPr = escapeHtml(data.nomor_pr || '-');
            const tujuan = escapeHtml(data.tujuan_pengadaan || '-');
            const nilaiPr = escapeHtml(data.nilai_pr || '—');
            const keterangan = escapeHtml(data.keterangan || '-');
            const requestedBy = escapeHtml(data.requested_name || '-');
            const requestedAt = escapeHtml(data.requested_at || '-');
            const status = data.status || 'PENDING';
            const rowId = data.id;

            const ketHtml = keterangan === '-'
                ? '<span class="pr-d-empty">Tidak ada keterangan</span>'
                : keterangan;

            // Status badge
            let statusBadge = '';
            if (status === 'PENDING') {
                statusBadge = '<span class="pr-d-badge pr-d-badge-pending">⏳ PENDING</span>';
            } else if (status === 'APPROVED') {
                statusBadge = '<span class="pr-d-badge pr-d-badge-approved">✓ APPROVED</span>';
            } else if (status === 'REJECTED') {
                statusBadge = '<span class="pr-d-badge pr-d-badge-rejected">✗ REJECTED</span>';
            }

            // Diproses oleh & waktu proses
            let processedBy = '—';
            let processedAt = '—';
            let processedClass = '';
            let reasonHtml = '';

            if (status === 'APPROVED') {
                processedBy = escapeHtml(data.approved_by || '—');
                processedAt = escapeHtml(data.approved_at || '—');
                processedClass = 'pr-d-footer-approved';
            } else if (status === 'REJECTED') {
                processedBy = escapeHtml(data.rejected_by || '—');
                processedAt = escapeHtml(data.rejected_at || '—');
                processedClass = 'pr-d-footer-rejected';
                if (data.rejected_reason) {
                    reasonHtml = `
                            <div class="pr-d-section">
                                <div class="pr-d-label">❌ Alasan Penolakan</div>
                                <div class="pr-d-box pr-d-box-reject">${escapeHtml(data.rejected_reason)}</div>
                            </div>
                        `;
                }
            }

            // Action buttons (only PENDING)
            let actionHtml = '';
            if (status === 'PENDING') {
                actionHtml = `
                        <div class="pr-d-actions">
                            <div class="pr-d-actions-label">Aksi</div>
                            <div class="pr-d-actions-btns">
                                <button type="button" class="pr-d-btn pr-d-btn-approve" onclick="Swal.close(); setTimeout(function(){ approveReceipt(${rowId}) }, 200)">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                    Setujui
                                </button>
                                <button type="button" class="pr-d-btn pr-d-btn-reject" onclick="Swal.close(); setTimeout(function(){ rejectReceipt(${rowId}) }, 200)">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                                    Tolak
                                </button>
                            </div>
                        </div>
                    `;
            } else {
                actionHtml = `
                        <div class="pr-d-actions">
                            <div class="pr-d-actions-label">Aksi</div>
                            <div class="pr-d-done">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                Sudah diproses
                            </div>
                        </div>
                    `;
            }

            const html = `
                    <div class="pr-d-wrap">
                        <div class="pr-d-nomor">
                            <div class="pr-d-nomor-label">Nomor PR</div>
                            <div class="pr-d-nomor-val">${nomorPr}</div>
                        </div>

                        <div class="pr-d-section">
                            <div class="pr-d-label">🎯 Tujuan Pengadaan</div>
                            <div class="pr-d-box">${tujuan}</div>
                        </div>

                        <div class="pr-d-price-card">
                            <div class="pr-d-price-icon">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <div class="pr-d-price-label">Harga / Nilai PR</div>
                                <div class="pr-d-price-value">${nilaiPr}</div>
                            </div>
                        </div>

                        <div class="pr-d-section">
                            <div class="pr-d-label">📝 Keterangan Tambahan</div>
                            <div class="pr-d-box pr-d-box-sm">${ketHtml}</div>
                        </div>

                        ${reasonHtml}

                        <div class="pr-d-grid-4">
                            <div class="pr-d-footer">
                                <div class="pr-d-footer-label">Diajukan Oleh</div>
                                <div class="pr-d-footer-val">${requestedBy}</div>
                            </div>
                            <div class="pr-d-footer">
                                <div class="pr-d-footer-label">Waktu Request</div>
                                <div class="pr-d-footer-val">${requestedAt}</div>
                            </div>
                            <div class="pr-d-footer ${processedClass}">
                                <div class="pr-d-footer-label">Diproses Oleh</div>
                                <div class="pr-d-footer-val">${processedBy}</div>
                            </div>
                            <div class="pr-d-footer">
                                <div class="pr-d-footer-label">Waktu Proses</div>
                                <div class="pr-d-footer-val">${processedAt}</div>
                            </div>
                        </div>

                        <div class="pr-d-status-row">
                            <div class="pr-d-status-label">Status</div>
                            ${statusBadge}
                        </div>

                        ${actionHtml}
                    </div>
                `;

            Swal.fire({
                title: '📋 Detail Pengadaan PR',
                html: html,
                showConfirmButton: false,
                showCloseButton: true,
                customClass: {
                    popup: 'swal2-pr-popup',
                    closeButton: 'swal2-pr-close',
                    title: 'swal2-pr-title'
                },
                backdrop: 'rgba(0,0,0,0.5)'
            });
        });

        const duplicateCheckUrl = @json(route('approval.pr.duplicate-check', ['id' => '__ID__']));
        const approveUrl = @json(route('approval.pr.approve', ['id' => '__ID__']));

        function approvalPopupClasses() {
            return {
                popup: 'swal2-approval-popup',
                title: 'swal2-approval-title',
                htmlContainer: 'swal2-approval-html',
                confirmButton: 'swal2-approval-confirm',
                cancelButton: 'swal2-approval-cancel'
            };
        }

        function submitApproval(id, confirmDuplicate) {
            Swal.fire({
                title: 'Memproses persetujuan',
                html: '<div class="approval-loading"><span></span><p>Validasi ulang dan menyimpan data PR...</p></div>',
                showConfirmButton: false,
                allowOutsideClick: false,
                allowEscapeKey: false,
                customClass: approvalPopupClasses()
            });

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = approveUrl.replace('__ID__', encodeURIComponent(id));

            const fields = {
                _token: @json(csrf_token()),
                confirm_duplicate: confirmDuplicate ? '1' : '0'
            };

            Object.entries(fields).forEach(([name, value]) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value;
                form.appendChild(input);
            });

            document.body.appendChild(form);
            form.submit();
        }

        function duplicateSourceHtml(source, link) {
            const records = (source.records || []).map(record => `
                <div class="approval-conflict-record">
                    <div>
                        <strong>${escapeHtml(record.document_no || '-')}</strong>
                        <span>${escapeHtml(record.description || '-')}</span>
                        ${record.meta ? `<small>${escapeHtml(record.meta)}</small>` : ''}
                    </div>
                </div>
            `).join('');

            return `
                <section class="approval-conflict-source">
                    <div class="approval-conflict-source-head">
                        <div>
                            <span class="approval-conflict-dot"></span>
                            <strong>${escapeHtml(source.label || 'Data terkait')}</strong>
                            <small>${Number(source.count || 0)} data</small>
                        </div>
                        ${link ? `<a href="${escapeHtml(link)}" target="_blank" rel="noopener noreferrer">Periksa data</a>` : ''}
                    </div>
                    ${records}
                </section>
            `;
        }

        window.approveReceipt = async function (id) {
            Swal.fire({
                title: 'Memeriksa nomor PR',
                html: '<div class="approval-loading"><span></span><p>Mencari data terkait di PPBJ, SPPH, dan SP...</p></div>',
                showConfirmButton: false,
                allowOutsideClick: false,
                allowEscapeKey: false,
                customClass: approvalPopupClasses()
            });

            try {
                const response = await fetch(
                    duplicateCheckUrl.replace('__ID__', encodeURIComponent(id)),
                    { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }
                );
                const data = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(data.message || 'Pemeriksaan nomor PR gagal.');
                }

                if (!data.has_conflicts) {
                    const result = await Swal.fire({
                        title: 'Setujui penerimaan PR?',
                        html: `
                            <div class="approval-safe-state">
                                <div class="approval-safe-icon">✓</div>
                                <div>
                                    <strong>${escapeHtml(data.pr_number || '-')}</strong>
                                    <p>Nomor PR belum ditemukan pada Management PPBJ, SPPH, maupun SP. PPBJ baru akan dibuat setelah disetujui.</p>
                                </div>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Ya, setujui PR',
                        cancelButtonText: 'Batal',
                        reverseButtons: true,
                        focusCancel: true,
                        customClass: approvalPopupClasses()
                    });

                    if (result.isConfirmed) submitApproval(id, false);
                    return;
                }

                const sources = (data.sources || []).map(source =>
                    duplicateSourceHtml(source, data.links?.[source.key])
                ).join('');

                const result = await Swal.fire({
                    title: 'Nomor PR sudah digunakan',
                    html: `
                        <div class="approval-conflict-wrap">
                            <div class="approval-conflict-number">
                                <span>Nomor PR</span>
                                <strong>${escapeHtml(data.pr_number || '-')}</strong>
                                <small>Ditemukan ${Number(data.record_count || 0)} data pada ${Number(data.source_count || 0)} bagian.</small>
                            </div>
                            <div class="approval-conflict-list">${sources}</div>
                            <div class="approval-overwrite-warning">
                                <strong>Dampak jika tetap disetujui</strong>
                                <p>Data dasar PR terbaru akan memperbarui data PR pada Management PPBJ. Dokumen dan riwayat proses SPPH/SP yang sudah ada tetap dipertahankan.</p>
                            </div>
                            <p class="approval-conflict-advice">Periksa dan lakukan perubahan pada data terkait terlebih dahulu bila nomor ini tidak seharusnya sama. Pastikan kembali sebelum menyetujui.</p>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Tetap setujui & perbarui',
                    cancelButtonText: 'Batal, periksa dahulu',
                    reverseButtons: true,
                    focusCancel: true,
                    customClass: {
                        ...approvalPopupClasses(),
                        confirmButton: 'swal2-approval-confirm swal2-approval-confirm-danger'
                    },
                    width: 680
                });

                if (result.isConfirmed) submitApproval(id, true);
            } catch (error) {
                Swal.fire({
                    title: 'Belum dapat memeriksa data',
                    text: error.message || 'Silakan coba kembali.',
                    icon: 'error',
                    confirmButtonText: 'Tutup',
                    customClass: approvalPopupClasses()
                });
            }
        };

        window.rejectReceipt = function (id) {
            Swal.fire({
                title: 'Reject Request?',
                html: 'Anda akan <strong>menolak</strong> penerimaan PR ini.',
                input: 'textarea',
                inputLabel: 'Alasan Penolakan (Wajib)',
                inputPlaceholder: 'Contoh: PR belum diterima secara fisik, data tidak lengkap, dll.',
                inputAttributes: { 'rows': 4, 'maxlength': 255 },
                showCancelButton: true,
                confirmButtonColor: '#EF4444',
                cancelButtonColor: '#6B7280',
                confirmButtonText: '✗ Ya, Tolak',
                cancelButtonText: 'Batal',
                preConfirm: (value) => {
                    const reason = (value || '').trim();
                    if (!reason) { Swal.showValidationMessage('Alasan penolakan wajib diisi'); return false; }
                    if (reason.length < 5) { Swal.showValidationMessage('Alasan minimal 5 karakter'); return false; }
                    return reason;
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        title: 'Memproses...',
                        html: '<div style="display:flex;justify-content:center;"><div style="width:60px;height:60px;border:5px solid #E5E7EB;border-top-color:#EF4444;border-radius:50%;animation:spin 1s linear infinite;"></div></div><style>@keyframes spin{to{transform:rotate(360deg)}}</style>',
                        showConfirmButton: false,
                        allowOutsideClick: false
                    });
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = `/approval/pr-receipts/${id}/reject`;
                    const csrf = document.createElement('input');
                    csrf.type = 'hidden';
                    csrf.name = '_token';
                    csrf.value = '{{ csrf_token() }}';
                    const reason = document.createElement('input');
                    reason.type = 'hidden';
                    reason.name = 'reason';
                    reason.value = result.value;
                    form.appendChild(csrf);
                    form.appendChild(reason);
                    document.body.appendChild(form);
                    form.submit();
                }
            });
        };

        setTimeout(() => {
            ['#alert-success', '#alert-warning', '#alert-error'].forEach(id => {
                const el = document.querySelector(id);
                if (el) {
                    el.style.transition = 'opacity 0.5s ease-out';
                    el.style.opacity = '0';
                    setTimeout(() => el.remove(), 500);
                }
            });
        }, 7000);
    </script>

    <style>
        @keyframes slideInRight {
            from {
                opacity: 0;
                transform: translateX(20px);
            }

            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        .animate-slide-in-right {
            animation: slideInRight 0.4s ease-out;
        }

        .line-clamp-2 {
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        /* ========== POPUP ========== */
        .swal2-pr-popup {
            width: fit-content !important;
            max-width: 640px !important;
            min-width: 340px !important;
            border-radius: 16px !important;
            padding: 0 !important;
            background: #FFFFFF !important;
            color: #111827 !important;
        }

        .dark .swal2-pr-popup {
            background: #1F2937 !important;
            color: #F9FAFB !important;
        }

        .swal2-pr-popup .swal2-header {
            padding: 20px 24px 14px !important;
            border-bottom: 1px solid #E5E7EB;
            margin: 0 !important;
        }

        .dark .swal2-pr-popup .swal2-header {
            border-bottom-color: #374151;
        }

        .swal2-pr-title {
            font-size: 17px !important;
            font-weight: 700 !important;
            color: #111827 !important;
            margin: 0 !important;
            text-align: left !important;
        }

        .dark .swal2-pr-title {
            color: #F3F4F6 !important;
        }

        .swal2-pr-popup .swal2-html-container {
            padding: 20px 24px 24px !important;
            margin: 0 !important;
            overflow: visible !important;
            text-align: left !important;
        }

        .swal2-pr-close {
            color: #9CA3AF !important;
            top: 14px !important;
            right: 18px !important;
        }

        .swal2-pr-close:hover {
            color: #374151 !important;
        }

        .dark .swal2-pr-close {
            color: #6B7280 !important;
        }

        .dark .swal2-pr-close:hover {
            color: #E5E7EB !important;
        }

        /* ========== MODAL CONTENT ========== */
        .pr-d-wrap {
            text-align: left;
            font-family: system-ui, -apple-system, sans-serif;
        }

        .pr-d-nomor {
            margin-bottom: 18px;
            padding: 14px 16px;
            background: #EFF6FF;
            border-radius: 12px;
            border-left: 4px solid #3B82F6;
        }

        .dark .pr-d-nomor {
            background: rgba(30, 58, 138, 0.15);
            border-left-color: #60A5FA;
        }

        .pr-d-nomor-label {
            font-size: 11px;
            font-weight: 700;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 3px;
        }

        .dark .pr-d-nomor-label {
            color: #9CA3AF;
        }

        .pr-d-nomor-val {
            font-size: 15px;
            font-weight: 700;
            color: #1E40AF;
            font-family: monospace;
        }

        .dark .pr-d-nomor-val {
            color: #93C5FD;
        }

        .pr-d-section {
            margin-bottom: 18px;
        }

        .pr-d-label {
            font-size: 11px;
            font-weight: 700;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .dark .pr-d-label {
            color: #9CA3AF;
        }

        .pr-d-box {
            padding: 14px 16px;
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            border-radius: 12px;
            font-size: 14px;
            color: #1F2937;
            line-height: 1.7;
            white-space: pre-wrap;
            word-break: break-word;
            max-height: 250px;
            overflow-y: auto;
            text-align: left;
        }

        .dark .pr-d-box {
            background: #111827;
            border-color: #374151;
            color: #E5E7EB;
        }

        .pr-d-price-card {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: -4px 0 18px;
            padding: 14px 16px;
            border-radius: 14px;
            border: 1px solid #BBF7D0;
            background: linear-gradient(135deg, #ECFDF5, #F0FDFA);
        }

        .dark .pr-d-price-card {
            border-color: rgba(52, 211, 153, .26);
            background: linear-gradient(135deg, rgba(6, 78, 59, .24), rgba(20, 83, 45, .16));
        }

        .pr-d-price-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #047857;
            background: #D1FAE5;
            flex-shrink: 0;
        }

        .dark .pr-d-price-icon {
            color: #A7F3D0;
            background: rgba(16, 185, 129, .18);
        }

        .pr-d-price-label {
            font-size: 10px;
            font-weight: 800;
            color: #047857;
            text-transform: uppercase;
            letter-spacing: .08em;
            margin-bottom: 2px;
        }

        .dark .pr-d-price-label {
            color: #6EE7B7;
        }

        .pr-d-price-value {
            font-size: 18px;
            line-height: 1.2;
            font-weight: 900;
            color: #064E3B;
        }

        .dark .pr-d-price-value {
            color: #ECFDF5;
        }

        .pr-d-box-sm {
            max-height: 200px;
            color: #4B5563;
        }

        .dark .pr-d-box-sm {
            color: #D1D5DB;
        }

        .pr-d-box-reject {
            background: #FEF2F2;
            border-color: #FECACA;
            color: #991B1B;
        }

        .dark .pr-d-box-reject {
            background: rgba(127, 29, 29, 0.12);
            border-color: #7F1D1D;
            color: #FCA5A5;
        }

        .pr-d-empty {
            color: #9CA3AF;
            font-style: italic;
        }

        .dark .pr-d-empty {
            color: #6B7280;
        }

        /* 4-column grid for info */
        .pr-d-grid-4 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 18px;
        }

        .pr-d-footer {
            padding: 12px 14px;
            background: #F3F4F6;
            border-radius: 10px;
        }

        .dark .pr-d-footer {
            background: #111827;
        }

        .pr-d-footer-label {
            font-size: 10px;
            font-weight: 700;
            color: #9CA3AF;
            text-transform: uppercase;
            margin-bottom: 4px;
        }

        .dark .pr-d-footer-label {
            color: #6B7280;
        }

        .pr-d-footer-val {
            font-size: 13px;
            font-weight: 600;
            color: #374151;
        }

        .dark .pr-d-footer-val {
            color: #E5E7EB;
        }

        .pr-d-footer-approved .pr-d-footer-val {
            color: #047857;
        }

        .dark .pr-d-footer-approved .pr-d-footer-val {
            color: #6EE7B7;
        }

        .pr-d-footer-rejected .pr-d-footer-val {
            color: #B91C1C;
        }

        .dark .pr-d-footer-rejected .pr-d-footer-val {
            color: #FCA5A5;
        }

        /* Status row */
        .pr-d-status-row {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 16px;
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            border-radius: 12px;
            margin-bottom: 18px;
        }

        .dark .pr-d-status-row {
            background: #111827;
            border-color: #374151;
        }

        .pr-d-status-label {
            font-size: 11px;
            font-weight: 700;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            white-space: nowrap;
        }

        .dark .pr-d-status-label {
            color: #9CA3AF;
        }

        /* Badges */
        .pr-d-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            border-radius: 9999px;
            font-size: 12px;
            font-weight: 700;
            color: #fff;
        }

        .pr-d-badge-pending {
            background: #EAB308;
        }

        .pr-d-badge-approved {
            background: #059669;
        }

        .pr-d-badge-rejected {
            background: #DC2626;
        }

        /* Actions */
        .pr-d-actions {
            margin-bottom: 0;
        }

        .pr-d-actions-label {
            font-size: 11px;
            font-weight: 700;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 10px;
        }

        .dark .pr-d-actions-label {
            color: #9CA3AF;
        }

        .pr-d-actions-btns {
            display: flex;
            gap: 10px;
        }

        .pr-d-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            color: #fff;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .pr-d-btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15);
        }

        .pr-d-btn:active {
            transform: translateY(0);
        }

        .pr-d-btn-approve {
            background: #059669;
        }

        .pr-d-btn-approve:hover {
            background: #047857;
        }

        .pr-d-btn-reject {
            background: #DC2626;
        }

        .pr-d-btn-reject:hover {
            background: #B91C1C;
        }

        .pr-d-done {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            color: #9CA3AF;
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            font-style: italic;
        }

        .dark .pr-d-done {
            color: #6B7280;
            background: #111827;
            border-color: #374151;
        }

        /* Tombol detail di tabel */
        .btn-detail-pr {
            position: relative;
            overflow: hidden;
            cursor: pointer;
        }

        .btn-detail-pr::after {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(120deg, transparent, rgba(59, 130, 246, 0.1), transparent);
            transform: translateX(-100%);
            transition: transform 0.4s ease;
        }

        .btn-detail-pr:hover::after {
            transform: translateX(100%);
        }

        /* ========== VALIDASI DUPLIKAT APPROVAL ========== */
        .swal2-approval-popup {
            width: min(680px, calc(100vw - 28px)) !important;
            border: 1px solid #E2E8F0 !important;
            border-radius: 22px !important;
            background: #FFFFFF !important;
            color: #0F172A !important;
            box-shadow: 0 28px 70px rgba(15, 23, 42, .24) !important;
        }

        .dark .swal2-approval-popup {
            border-color: #334155 !important;
            background: #111827 !important;
            color: #F8FAFC !important;
            box-shadow: 0 28px 80px rgba(0, 0, 0, .58) !important;
        }

        .swal2-approval-title {
            padding: 24px 26px 4px !important;
            color: #0F172A !important;
            font-size: 22px !important;
            font-weight: 850 !important;
            letter-spacing: -.02em !important;
        }

        .dark .swal2-approval-title {
            color: #F8FAFC !important;
        }

        .swal2-approval-html {
            margin: 14px 26px 4px !important;
            color: #475569 !important;
            text-align: left !important;
        }

        .dark .swal2-approval-html {
            color: #CBD5E1 !important;
        }

        .swal2-approval-popup .swal2-actions {
            width: auto !important;
            margin: 20px 26px 24px !important;
            gap: 10px !important;
        }

        .swal2-approval-confirm,
        .swal2-approval-cancel {
            margin: 0 !important;
            border-radius: 11px !important;
            padding: 11px 17px !important;
            font-size: 13px !important;
            font-weight: 800 !important;
            box-shadow: none !important;
        }

        .swal2-approval-confirm {
            background: #059669 !important;
            color: #FFFFFF !important;
        }

        .swal2-approval-confirm:hover {
            background: #047857 !important;
        }

        .swal2-approval-confirm-danger {
            background: #DC2626 !important;
        }

        .swal2-approval-confirm-danger:hover {
            background: #B91C1C !important;
        }

        .swal2-approval-cancel {
            border: 1px solid #CBD5E1 !important;
            background: #F8FAFC !important;
            color: #334155 !important;
        }

        .dark .swal2-approval-cancel {
            border-color: #475569 !important;
            background: #1E293B !important;
            color: #E2E8F0 !important;
        }

        .approval-loading {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 14px;
            min-height: 76px;
            text-align: left;
        }

        .approval-loading span {
            width: 30px;
            height: 30px;
            flex: 0 0 auto;
            border: 3px solid #D1FAE5;
            border-top-color: #059669;
            border-radius: 999px;
            animation: approvalSpin .75s linear infinite;
        }

        .dark .approval-loading span {
            border-color: #334155;
            border-top-color: #34D399;
        }

        .approval-loading p {
            margin: 0;
            color: #475569;
            font-size: 14px;
            font-weight: 650;
        }

        .dark .approval-loading p {
            color: #CBD5E1;
        }

        @keyframes approvalSpin {
            to { transform: rotate(360deg); }
        }

        .approval-safe-state {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            padding: 16px;
            border: 1px solid #A7F3D0;
            border-radius: 15px;
            background: #ECFDF5;
        }

        .dark .approval-safe-state {
            border-color: rgba(52, 211, 153, .35);
            background: rgba(6, 78, 59, .25);
        }

        .approval-safe-icon {
            display: grid;
            width: 36px;
            height: 36px;
            flex: 0 0 auto;
            place-items: center;
            border-radius: 11px;
            background: #059669;
            color: #FFFFFF;
            font-weight: 900;
        }

        .approval-safe-state strong {
            display: block;
            color: #065F46;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .dark .approval-safe-state strong {
            color: #A7F3D0;
        }

        .approval-safe-state p {
            margin: 5px 0 0;
            color: #047857;
            font-size: 13px;
            line-height: 1.55;
        }

        .dark .approval-safe-state p {
            color: #D1FAE5;
        }

        .approval-conflict-wrap {
            display: grid;
            gap: 13px;
        }

        .approval-conflict-number {
            display: grid;
            gap: 3px;
            padding: 14px 16px;
            border: 1px solid #FCA5A5;
            border-radius: 14px;
            background: #FEF2F2;
        }

        .dark .approval-conflict-number {
            border-color: rgba(248, 113, 113, .42);
            background: rgba(127, 29, 29, .2);
        }

        .approval-conflict-number span {
            color: #991B1B;
            font-size: 10px;
            font-weight: 850;
            letter-spacing: .1em;
            text-transform: uppercase;
        }

        .approval-conflict-number strong {
            color: #7F1D1D;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 16px;
            overflow-wrap: anywhere;
        }

        .approval-conflict-number small {
            color: #B91C1C;
            font-size: 11px;
        }

        .dark .approval-conflict-number span,
        .dark .approval-conflict-number small {
            color: #FCA5A5;
        }

        .dark .approval-conflict-number strong {
            color: #FEE2E2;
        }

        .approval-conflict-list {
            display: grid;
            max-height: 285px;
            gap: 9px;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding-right: 3px;
        }

        .approval-conflict-source {
            overflow: hidden;
            border: 1px solid #E2E8F0;
            border-radius: 13px;
            background: #FFFFFF;
        }

        .dark .approval-conflict-source {
            border-color: #334155;
            background: #0F172A;
        }

        .approval-conflict-source-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 11px 13px;
            background: #F8FAFC;
        }

        .dark .approval-conflict-source-head {
            background: #1E293B;
        }

        .approval-conflict-source-head > div {
            display: flex;
            align-items: center;
            min-width: 0;
            gap: 7px;
        }

        .approval-conflict-dot {
            width: 8px;
            height: 8px;
            flex: 0 0 auto;
            border-radius: 99px;
            background: #EF4444;
            box-shadow: 0 0 0 4px #FEE2E2;
        }

        .dark .approval-conflict-dot {
            box-shadow: 0 0 0 4px rgba(239, 68, 68, .17);
        }

        .approval-conflict-source-head strong {
            color: #1E293B;
            font-size: 12px;
        }

        .dark .approval-conflict-source-head strong {
            color: #F1F5F9;
        }

        .approval-conflict-source-head small {
            color: #64748B;
            font-size: 10px;
        }

        .dark .approval-conflict-source-head small {
            color: #94A3B8;
        }

        .approval-conflict-source-head a {
            flex: 0 0 auto;
            border-radius: 8px;
            background: #E0E7FF;
            padding: 6px 9px;
            color: #3730A3;
            font-size: 10px;
            font-weight: 800;
            text-decoration: none;
        }

        .dark .approval-conflict-source-head a {
            background: rgba(79, 70, 229, .25);
            color: #C7D2FE;
        }

        .approval-conflict-record {
            padding: 11px 13px;
            border-top: 1px solid #F1F5F9;
        }

        .dark .approval-conflict-record {
            border-top-color: #1E293B;
        }

        .approval-conflict-record div {
            display: grid;
            gap: 3px;
        }

        .approval-conflict-record strong {
            color: #0F172A;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .dark .approval-conflict-record strong {
            color: #F8FAFC;
        }

        .approval-conflict-record span {
            color: #475569;
            font-size: 11px;
            line-height: 1.45;
        }

        .dark .approval-conflict-record span {
            color: #CBD5E1;
        }

        .approval-conflict-record small {
            color: #64748B;
            font-size: 10px;
        }

        .dark .approval-conflict-record small {
            color: #94A3B8;
        }

        .approval-overwrite-warning {
            padding: 13px 14px;
            border: 1px solid #FCD34D;
            border-radius: 13px;
            background: #FFFBEB;
        }

        .dark .approval-overwrite-warning {
            border-color: rgba(245, 158, 11, .42);
            background: rgba(120, 53, 15, .2);
        }

        .approval-overwrite-warning strong {
            display: block;
            margin-bottom: 4px;
            color: #92400E;
            font-size: 12px;
        }

        .dark .approval-overwrite-warning strong {
            color: #FDE68A;
        }

        .approval-overwrite-warning p,
        .approval-conflict-advice {
            margin: 0;
            color: #78350F;
            font-size: 11px;
            line-height: 1.55;
        }

        .dark .approval-overwrite-warning p {
            color: #FEF3C7;
        }

        .approval-conflict-advice {
            color: #64748B;
        }

        .dark .approval-conflict-advice {
            color: #94A3B8;
        }

        @media (max-width: 640px) {
            .swal2-approval-title {
                padding-inline: 18px !important;
                font-size: 19px !important;
            }

            .swal2-approval-html {
                margin-inline: 18px !important;
            }

            .swal2-approval-popup .swal2-actions {
                margin-inline: 18px !important;
            }

            .approval-conflict-source-head {
                align-items: flex-start;
            }
        }
    </style>
@endpush
