@php
    $currentYear = \App\Support\ProcurementYear::current();
    $yearParams = array_filter($yearParams ?? [], 'is_scalar');
    $years = array_unique([$currentYear, ...range($currentYear - 1, $currentYear - 8), ...($procurementYear === 'all' ? [] : [$procurementYear])]);
    rsort($years, SORT_NUMERIC);
    $isArchive = is_int($procurementYear) && $procurementYear < $currentYear;
    $shortcutYear = $procurementYear === $currentYear ? $currentYear - 1 : $currentYear;
@endphp
@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/app/procurement-year.css') }}?v={{ filemtime(public_path('assets/app/procurement-year.css')) }}">
    @endpush
@endonce
<section id="procurementYearScope" class="procurement-year" aria-labelledby="procurementYearTitle" data-procurement-year="{{ $procurementYear }}" data-timezone="{{ config('app.timezone') }}">
    <div class="procurement-year__heading">
        <span class="procurement-year__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                @if($isArchive)
                    <path d="M4 8h16v12H4zM3 4h18v4H3zM9 12h6"/>
                @else
                    <path d="M4 6h16v14H4zM8 4v4m8-4v4M4 10h16m-11 5h2m3 0h2"/>
                @endif
            </svg>
        </span>
        <div>
            <h2 class="procurement-year__title" id="procurementYearTitle">
            {{ $procurementYear === 'all' ? 'Semua tahun pengadaan' : ($procurementYear < $currentYear ? 'Arsip '.$procurementYear : 'Tahun pengadaan '.$procurementYear) }}
            </h2>
            <p class="procurement-year__caption">
                {{ $isArchive ? 'Telusuri dokumen dan riwayat pengadaan tahun ini.' : 'Pilih tahun untuk melihat daftar dan mengekspor dokumennya.' }}
            </p>
        </div>
    </div>
    <form method="GET" action="{{ $yearUrl }}" class="procurement-year__actions">
        @foreach($yearParams as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <label for="procurementYearSelect" class="sr-only">Pilih tahun pengadaan</label>
        <select id="procurementYearSelect" name="tahun" class="procurement-year__select">
            @foreach($years as $year)
                <option value="{{ $year }}" @selected($procurementYear === $year)>{{ $year < $currentYear ? 'Arsip '.$year : $year }}</option>
            @endforeach
            <option value="all" @selected($procurementYear === 'all')>Semua tahun</option>
        </select>
        <button type="submit" class="procurement-year__submit">Buka tahun</button>
        <a class="procurement-year__shortcut" href="{{ $yearUrl.'?'.http_build_query($yearParams + ['tahun' => $shortcutYear]) }}">
            {{ $shortcutYear < $currentYear ? 'Arsip '.$shortcutYear : 'Tahun '.$shortcutYear }} <span aria-hidden="true">→</span>
        </a>
    </form>
</section>
