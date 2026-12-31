const SP_PAGE_CONFIG = window.SP_PAGE_CONFIG || {};
        const SATUANS = SP_PAGE_CONFIG.satuans || [];
        const SATUAN_STORE_URL = SP_PAGE_CONFIG.satuanStoreUrl;
        const ADD_SATUAN_VALUE = '__add_satuan__';
        const ITEMS_API = '/sp/';
        const CHECK_URL_SP = SP_PAGE_CONFIG.checkUrl;
        const SUGGEST_URL_SP = SP_PAGE_CONFIG.suggestUrl;
        const POLL_URL_SP = SP_PAGE_CONFIG.pollUrl;
        const PRESENCE_URL = SP_PAGE_CONFIG.presenceUrl;
        const PRESENCE_START = SP_PAGE_CONFIG.presenceStartUrl;
        const PRESENCE_STOP = SP_PAGE_CONFIG.presenceStopUrl;
        const PPBJ_OPTIONS_URL = SP_PAGE_CONFIG.ppbjOptionsUrl;
        const PPBJ_CHECK_URL = SP_PAGE_CONFIG.ppbjCheckUrl;
        const VENDOR_SEARCH_URL = SP_PAGE_CONFIG.vendorSearchUrl;
        const ORACLE_MODE_SP = Boolean(SP_PAGE_CONFIG.oracleMode);
        const SP_AUTO_URL = SP_PAGE_CONFIG.autoUrl;
        const SP_ORACLE_URL = SP_PAGE_CONFIG.oracleUrl;

        let lastIdSp = Number(SP_PAGE_CONFIG.lastId || 0);
        let searchTimer = null, modalOpen = false;
        let secureDeleteSearchSnapshot = null;
        let currentPrMode = 'ppbj', currentEditPrMode = 'ppbj';
        let editModalLoadSerial = 0;
        const spAllocationState = {
            add: { items: [], values: {}, mode: 'automatic' },
            edit: { items: [], values: {}, mode: 'automatic' }
        };
        const IS_FIRST_PAGE = Boolean(SP_PAGE_CONFIG.firstPage);
        const HAS_FILTER = Boolean(SP_PAGE_CONFIG.hasFilter);

        /* BEGIN SP LOOKUP READS */
        const spLookupRequests = new Map(), spLookupCleanups = new Map();
        let spSuggestionSerial = 0;
        function cancelSpLookup(key) { spLookupRequests.get(key)?.cancel(); }
        function cancelSpFormLookups() {
            spLookupCleanups.forEach(cancel => cancel());
            Array.from(spLookupRequests.values()).forEach(request => request.cancel());
        }
        function appendSpLookupRetry(container, retry) {
            if (!container) return;
            const button = document.createElement('button');
            button.type = 'button'; button.className = 'ml-2 text-xs font-semibold underline text-blue-600 dark:text-blue-300';
            button.textContent = 'Cek ulang'; button.addEventListener('click', retry); container.appendChild(button);
        }
        async function readSpLookup(key, rawUrl) {
            const url = new URL(rawUrl, window.location.origin);
            if (url.origin !== window.location.origin) throw new Error('Alamat pemeriksaan tidak valid. Muat ulang halaman.');
            cancelSpLookup(key);
            const controller = new AbortController();
            let rejectCancel, timer;
            const cancelled = new Promise((resolve, reject) => { rejectCancel = reject; });
            const request = { timedOut: false, cancel() {
                clearTimeout(timer); controller.abort();
                if (spLookupRequests.get(key) === request) spLookupRequests.delete(key);
                rejectCancel(new DOMException('Pemeriksaan dibatalkan.', 'AbortError'));
            }};
            spLookupRequests.set(key, request);
            timer = setTimeout(() => { request.timedOut = true; request.cancel(); }, 20000);
            try {
                return await Promise.race([cancelled, (async () => {
                    const response = await fetch(url.href, { signal: controller.signal, cache: 'no-store', credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    if (controller.signal.aborted) throw new DOMException('Pemeriksaan dibatalkan.', 'AbortError');
                    if ([401, 419].includes(response.status) || response.redirected) throw Object.assign(new Error('Sesi perlu diperbarui. Muat ulang halaman sebelum memeriksa kembali.'), { status: response.redirected ? 401 : response.status });
                    if (response.status === 429) throw Object.assign(new Error('Terlalu banyak pemeriksaan. Tunggu sebentar, lalu coba lagi.'), { status: 429 });
                    if (!response.ok || !response.headers.get('Content-Type')?.toLowerCase().includes('application/json')) throw Object.assign(new Error('Pemeriksaan belum berhasil. Periksa nomor dan tanggal, lalu coba lagi.'), { status: response.status });
                    const data = await response.json();
                    if (controller.signal.aborted || spLookupRequests.get(key) !== request) throw new DOMException('Pemeriksaan dibatalkan.', 'AbortError');
                    return data;
                })()]);
            } catch (error) {
                if (request.timedOut) throw new Error('Pemeriksaan terlalu lama. Silakan coba lagi.');
                if (['TypeError', 'SyntaxError'].includes(error.name)) throw new Error('Respons pemeriksaan belum lengkap. Coba lagi setelah koneksi stabil.');
                throw error;
            } finally {
                clearTimeout(timer);
                if (spLookupRequests.get(key) === request) spLookupRequests.delete(key);
            }
        }
        window.addEventListener('pagehide', cancelSpFormLookups);
        document.addEventListener('visibilitychange', () => { if (document.hidden) cancelSpFormLookups(); });
        /* END SP LOOKUP READS */

        // ── FIX BUG 2: Flag untuk mencegah change handler PPBJ menimpa field saat load edit ──
        let _suppressEditPpbjChange = false;

        // ═══════════════════════════════════════
        // PR MODE TOGGLE
        // ═══════════════════════════════════════
        function updatePrFinalValue() {
            const selected = $('#ppbjSelect').val() || [];
            $('#nomorPrFinal').val(currentPrMode === 'ppbj' ? (Array.isArray(selected) ? (selected[0] || '') : selected) : ($('#nomorPrManual').val() || '').trim());
            $('#nomorPrType').val(currentPrMode);
        }
        function updateEditPrFinalValue() {
            const selected = $('#editPpbjSelect').val() || [];
            $('#editNomorPrFinal').val(currentEditPrMode === 'ppbj' ? (Array.isArray(selected) ? (selected[0] || '') : selected) : ($('#editNomorPrManual').val() || '').trim());
            $('#editNomorPrType').val(currentEditPrMode);
        }

        function setPrMode(mode, reset = false) {
            spLookupCleanups.get('manual-pr:add')?.();
            const previousMode = currentPrMode;
            currentPrMode = mode;
            const $badge = $('#addDeskripsiBadge');
            const $deskripsi = $('#addDeskripsi');
            const $nilaiPrBadge = $('#addNilaiPrBadge');
            const $nilaiPr = $('#nilaiPrInput');

            if (mode === 'ppbj') {
                $('#ppbjModeBox').removeClass('hidden');
                $('#manualModeBox').addClass('hidden');
                $('#btnPpbjMode').addClass('active-mode');
                $('#btnManualMode').removeClass('active-mode');
                $('#ppbjSelect').prop('disabled', false).trigger('change.select2');
                if (reset) {
                    $('#nomorPrManual').val('');
                    $('#ppbjSelect').val(null).trigger('change');
                    if ($deskripsi.length) $deskripsi.val('').removeData('ppbjAutoValue');
                    if ($badge.length) $badge.addClass('hidden').html('');
                    if ($nilaiPrBadge.length) $nilaiPrBadge.addClass('hidden').html('');
                    if ($nilaiPr.length) $nilaiPr.val('');
                    $('#ppbjInfo').addClass('hidden');
                    $('#ppbjStatus').html('');
                } else if (previousMode !== 'ppbj' && $('#ppbjSelect').val()?.length) {
                    $('#ppbjSelect').trigger('change');
                }
                updatePrFinalValue();
            } else {
                $('#ppbjModeBox').addClass('hidden');
                $('#manualModeBox').removeClass('hidden');
                $('#btnPpbjMode').removeClass('active-mode');
                $('#btnManualMode').addClass('active-mode');
                $('#ppbjInfo').addClass('hidden');
                $('#ppbjStatus').html('');
                if ($badge.length) $badge.addClass('hidden').html('');
                if ($nilaiPrBadge.length) $nilaiPrBadge.addClass('hidden').html('');
                $('#ppbjSelect').prop('disabled', true).trigger('change.select2');
                if (reset) $('#nomorPrManual').val('');
                renderSpphVendorRecommendation('add', [], null);
                setSpAllocationItems('add', []);
                updatePrFinalValue();
            }
        }

        function setEditPrMode(mode, reset = false) {
            spLookupCleanups.get('manual-pr:edit')?.();
            cancelSpLookup('edit-ppbj');
            const editForm = document.getElementById('editFormSp');
            if (editForm) editForm.dataset.spPpbjState = 'ready';
            const previousMode = currentEditPrMode;
            currentEditPrMode = mode;
            const $badge = $('#editDeskripsiBadge');
            const $deskripsi = $('#editDeskripsiSp');
            const $nilaiPrBadge = $('#editNilaiPrBadge');
            const $nilaiPr = $('#editNilaiPr');

            if (mode === 'ppbj') {
                $('#editPpbjModeBox').removeClass('hidden');
                $('#editManualModeBox').addClass('hidden');
                $('#editBtnPpbjMode').addClass('active-mode');
                $('#editBtnManualMode').removeClass('active-mode');
                $('#editPpbjSelect').prop('disabled', false).trigger('change.select2');
                if (reset) {
                    $('#editNomorPrManual').val('');
                    $('#editPpbjSelect').val(null).trigger('change');
                    if ($deskripsi.length) $deskripsi.val('').removeData('ppbjAutoValue');
                    if ($badge.length) $badge.addClass('hidden').html('');
                    if ($nilaiPrBadge.length) $nilaiPrBadge.addClass('hidden').html('');
                    if ($nilaiPr.length) $nilaiPr.val('');
                    $('#editPpbjInfo').addClass('hidden');
                    $('#editPpbjStatus').html('');
                } else if (previousMode !== 'ppbj' && $('#editPpbjSelect').val()?.length) {
                    $('#editPpbjSelect').trigger('change');
                }
                updateEditPrFinalValue();
            } else {
                $('#editPpbjModeBox').addClass('hidden');
                $('#editManualModeBox').removeClass('hidden');
                $('#editBtnPpbjMode').removeClass('active-mode');
                $('#editBtnManualMode').addClass('active-mode');
                $('#editPpbjInfo').addClass('hidden');
                $('#editPpbjStatus').html('');
                if ($badge.length) $badge.addClass('hidden').html('');
                if ($nilaiPrBadge.length) $nilaiPrBadge.addClass('hidden').html('');
                $('#editPpbjSelect').prop('disabled', true).trigger('change.select2');
                if (reset) $('#editNomorPrManual').val('');
                renderSpphVendorRecommendation('edit', [], null);
                setSpAllocationItems('edit', []);
                updateEditPrFinalValue();
            }
        }

        function allocationPrefix(mode) {
            return mode === 'edit' ? 'edit' : 'add';
        }

        function allocationMoney(value) {
            if (typeof value === 'number') return Number.isFinite(value) ? value : 0;
            const cleaned = String(value ?? '').replace(/[^0-9,-]/g, '').replace(/\./g, '').replace(',', '.');
            const parsed = Number(cleaned);
            return Number.isFinite(parsed) ? parsed : 0;
        }

        function allocationSpValue(mode) {
            return allocationMoney(document.getElementById(mode === 'edit' ? 'editNilaiSp' : 'nilaiSpInput')?.value);
        }

        function setSpAllocationItems(mode, items, existingValues = null, existingMode = null) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            state.items = Array.isArray(items) ? items.map(item => ({
                ppbj_no: String(item.ppbj_no || ''),
                uraian: String(item.uraian || ''),
                nilai: Math.max(0, Number(item.nilai || 0))
            })).filter(item => item.ppbj_no) : [];

            if (existingValues && typeof existingValues === 'object') {
                state.values = Object.fromEntries(state.items.map(item => [item.ppbj_no, Math.max(0, Number(existingValues[item.ppbj_no] || 0))]));
                state.mode = existingMode === 'manual' ? 'manual' : 'automatic';
                renderSpAllocation(mode);
            } else {
                state.values = {};
                state.mode = 'automatic';
                autoAllocateSp(mode);
            }
        }

        function syncSpAllocationItemsAfterAutofill(mode, items, $select, selectionKey) {
            setSpAllocationItems(mode, items);

            // Select2 dan auto-fill vendor/item dapat memicu perubahan DOM pada frame yang sama.
            // Render ulang sekali sesudah frame selesai, tetapi hanya jika pilihan PR masih sama.
            window.requestAnimationFrame(() => {
                const currentValue = $select.val();
                const currentSelection = Array.isArray(currentValue)
                    ? currentValue.filter(Boolean)
                    : (currentValue ? [currentValue] : []);

                if (JSON.stringify(currentSelection) === selectionKey) {
                    setSpAllocationItems(mode, items);
                }
            });
        }

        function autoAllocateSp(mode) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            const totalSp = Math.max(0, allocationSpValue(mode));
            const totalPr = state.items.reduce((sum, item) => sum + item.nilai, 0);
            let allocated = 0;

            state.values = {};
            state.items.forEach((item, index) => {
                const weight = totalPr > 0 ? item.nilai / totalPr : (state.items.length ? 1 / state.items.length : 0);
                const value = index === state.items.length - 1 ? Math.max(0, totalSp - allocated) : Math.round(totalSp * weight);
                state.values[item.ppbj_no] = value;
                allocated += value;
            });
            state.mode = 'automatic';
            renderSpAllocation(mode);
        }

        function matchPrValuesForSp(mode) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            const totalPr = state.items.reduce((sum, item) => sum + item.nilai, 0);
            const input = document.getElementById(mode === 'edit' ? 'editNilaiSp' : 'nilaiSpInput');
            if (input) input.value = formatRupiahFromNumber(totalPr);
            state.values = Object.fromEntries(state.items.map(item => [item.ppbj_no, item.nilai]));
            state.mode = 'automatic';
            renderSpAllocation(mode);
            updateJampelPreview(mode);
            scheduleSpModeGuard(mode, 30);
        }

        function updateSpAllocationTotals(mode) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            const totalSp = Math.max(0, allocationSpValue(mode));
            const assigned = state.items.reduce((sum, item) => sum + Number(state.values[item.ppbj_no] || 0), 0);
            const difference = Math.round(totalSp - assigned);
            const totalPr = state.items.reduce((sum, item) => sum + item.nilai, 0);
            const totalSpEl = document.getElementById(`${mode}AllocationTotalSp`);
            const assignedEl = document.getElementById(`${mode}AllocationTotalAssigned`);
            const differenceEl = document.getElementById(`${mode}AllocationDifference`);
            const modeEl = document.getElementById(`${mode}AllocationMode`);
            const stateEl = document.getElementById(`${mode}AllocationState`);
            const overrideWrap = document.getElementById(`${mode}AllocationOverrideWrap`);

            if (totalSpEl) totalSpEl.textContent = `Rp ${number_format_dots(totalSp)}`;
            if (assignedEl) assignedEl.textContent = `Rp ${number_format_dots(assigned)}`;
            if (differenceEl) {
                differenceEl.textContent = `${difference < 0 ? '- ' : ''}Rp ${number_format_dots(Math.abs(difference))}`;
                differenceEl.classList.toggle('is-error', Math.abs(difference) > 1);
                differenceEl.classList.toggle('is-ok', Math.abs(difference) <= 1);
            }
            if (modeEl) modeEl.value = state.mode;
            if (stateEl) stateEl.textContent = state.mode === 'manual' ? 'Disesuaikan manual' : 'Proporsional otomatis';
            if (overrideWrap) {
                const needsOverride = totalSp > totalPr;
                overrideWrap.classList.toggle('hidden', !needsOverride);
            }
            return Math.abs(difference) <= 1;
        }

        function renderSpAllocation(mode) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            const panel = document.getElementById(`${mode}AllocationPanel`);
            const rows = document.getElementById(`${mode}AllocationRows`);
            if (!panel || !rows) return;

            panel.classList.toggle('hidden', state.items.length === 0);
            if (!state.items.length) {
                rows.innerHTML = '';
                return;
            }

            rows.innerHTML = state.items.map((item, index) => `
                <div class="sp-allocation-row">
                    <div class="sp-allocation-pr"><strong title="${escapedHtml(item.ppbj_no)}">${escapedHtml(item.ppbj_no)}</strong><span>${escapedHtml(item.uraian || 'Tanpa uraian')}</span></div>
                    <div class="sp-allocation-estimate"><span>Nilai PR</span><strong>Rp ${number_format_dots(item.nilai)}</strong></div>
                    <div>
                        <input type="hidden" name="allocations[${index}][ppbj_no]" value="${escapedHtml(item.ppbj_no)}">
                        <input class="sp-allocation-input" inputmode="numeric" name="allocations[${index}][value]" data-allocation-mode="${mode}" data-allocation-pr="${escapedHtml(item.ppbj_no)}" value="${number_format_dots(state.values[item.ppbj_no] || 0)}" aria-label="Alokasi ${escapedHtml(item.ppbj_no)}">
                    </div>
                </div>`).join('');

            rows.querySelectorAll('.sp-allocation-input').forEach(input => {
                input.addEventListener('input', () => {
                    const pr = input.dataset.allocationPr;
                    state.values[pr] = allocationMoney(input.value);
                    state.mode = 'manual';
                    updateSpAllocationTotals(mode);
                });
                input.addEventListener('blur', () => { input.value = number_format_dots(allocationMoney(input.value)); });
            });
            updateSpAllocationTotals(mode);
        }

        function validateSpAllocationBeforeSubmit(mode) {
            mode = allocationPrefix(mode);
            const state = spAllocationState[mode];
            if (!state.items.length) return true;
            if (!updateSpAllocationTotals(mode)) {
                Swal.fire({
                    icon: 'warning', title: 'Alokasi nilai belum seimbang',
                    text: 'Total alokasi seluruh PR harus sama dengan nilai SP. Gunakan hitung proporsional atau sesuaikan nilainya.',
                    ...swalThemeSp()
                });
                return false;
            }
            return true;
        }

        // ═══════════════════════════════════════
        // PPBJ SELECT2
        // ═══════════════════════════════════════
        function initPpbjSelect2(selector, infoId, statusId, contentId, onChangeCb, deskripsiId, badgeId) {
            const $sel = $(selector);
            const vendorPrefix = selector === '.edit-sp-ppbj-select' ? 'edit' : 'add';
            let requestSerial = 0;
            let activeRequest = null;
            const cleanupKey = `ppbj:${vendorPrefix}`;
            spLookupCleanups.get(cleanupKey)?.();
            spLookupCleanups.set(cleanupKey, () => { requestSerial++; activeRequest?.abort(); activeRequest = null; $('#' + statusId).empty(); });
            $sel.select2({
                placeholder: $sel.data('placeholder') || 'Pilih No. PPBJ...',
                allowClear: true, width: '100%', closeOnSelect: false, maximumSelectionLength: 20, minimumInputLength: 0,
                ajax: { url: PPBJ_OPTIONS_URL, dataType: 'json', timeout: 20000, delay: 300, data: p => ({ q: p.term || '' }), processResults: d => ({ results: Array.isArray(d?.results) ? d.results : [] }), cache: true },
                templateResult: item => {
                    if (item.loading) return 'Mencari...';
                    const $c = $('<div>').append($('<strong class="font-mono">').text(item.id));
                    if (item.uraian) $c.append($('<br>')).append($('<small>').text(item.uraian).css({ color: '#6b7280' }));
                    if (!item.has_spph) $c.append(' <span style="color:#f59e0b;font-size:10px">⚠️ Belum SPPH</span>');
                    if (item.spph_vendors && item.spph_vendors.length) $c.append(' <span style="color:#10b981;font-size:10px">✓ ' + item.spph_vendors.length + ' vendor SPPH</span>');
                    return $c;
                },
                templateSelection: item => item.id ? $('<span class="font-mono font-semibold">').text(item.id) : item.text
            });
            $sel.off('change.ppbjAutoFill').on('change.ppbjAutoFill', function (e) {
                if (vendorPrefix === 'edit' && !e._suppressCustom) {
                    cancelSpLookup('edit-ppbj');
                    document.getElementById('editFormSp').dataset.spPpbjState = 'ready';
                }
                const requestId = ++requestSerial;
                if (activeRequest && activeRequest.readyState !== 4) activeRequest.abort();
                activeRequest = null;
                // ── FIX BUG 2: Cek flag suppress — abaikan handler saat load edit modal ──
                if (e._suppressCustom) {
                    if (onChangeCb) onChangeCb();
                    return;
                }

                const rawValue = $(this).val();
                const selectedValues = Array.isArray(rawValue) ? rawValue.filter(Boolean) : (rawValue ? [rawValue] : []);
                const selectionKey = JSON.stringify(selectedValues);
                const val = selectedValues[0] || '';
                const $info = $('#' + infoId), $status = $('#' + statusId), $content = $('#' + contentId);
                const $deskripsi = deskripsiId ? $('#' + deskripsiId) : null;
                const $badge = badgeId ? $('#' + badgeId) : null;
                if (onChangeCb) onChangeCb(selectedValues);
                if (!val) {
                    $info.addClass('hidden'); $status.html('');
                    if ($badge) $badge.addClass('hidden').html('');
                    if ($deskripsi) $deskripsi.val('');
                    const $npb2 = selector === '.sp-ppbj-select' ? $('#addNilaiPrBadge') : $('#editNilaiPrBadge');
                    if ($npb2) $npb2.addClass('hidden').html('');
                    const $npInput2 = selector === '.sp-ppbj-select' ? $('#nilaiPrInput') : $('#editNilaiPr');
                    if ($npInput2) $npInput2.val('');
                    renderSpphVendorRecommendation(vendorPrefix, [], null);
                    resetSpItemsForPr(vendorPrefix === 'edit' ? 'edit' : 'add');
                    setSpAllocationItems(vendorPrefix, []);
                    return;
                }
                $status.html('<span class="text-gray-400">🔄 Memeriksa...</span>');
                activeRequest = $.ajax({url: PPBJ_CHECK_URL, dataType: 'json', timeout: 20000, data: { ppbj_no: val, ppbj_nos: selectedValues }}).done(function (d) {
                    const latestRawValue = $sel.val();
                    const latestValues = Array.isArray(latestRawValue) ? latestRawValue.filter(Boolean) : (latestRawValue ? [latestRawValue] : []);
                    const isActiveMode = vendorPrefix === 'edit' ? currentEditPrMode === 'ppbj' : currentPrMode === 'ppbj';
                    if (requestId !== requestSerial || JSON.stringify(latestValues) !== selectionKey || !isActiveMode) return;
                    if (!d || !['available', 'already_linked', 'cancelled', 'manual', 'empty'].includes(d.status)) {
                        $status.text('Hasil pemeriksaan PPBJ belum lengkap. Silakan coba lagi.');
                        appendSpLookupRetry($status[0], () => $sel.trigger('change'));
                        $info.addClass('hidden');
                        renderSpphVendorRecommendation(vendorPrefix, [], null);
                        setSpAllocationItems(vendorPrefix, []);
                        return;
                    }
                    $status.html('');
                    if (d.status === 'available') {
                        $status.html(`<span class="text-green-600 dark:text-green-400">✅ ${escapedHtml(d.message || 'PPBJ tersedia — akan otomatis terhubung')}</span>`);
                        $info.removeClass('hidden');
                        let html = renderPpbjPackageSummary(d);
                        if (d.spph_nomor) html += `<div><strong>SPPH:</strong> <span class="font-mono">${escapedHtml(d.spph_nomor)}</span></div>`;
                        if (d.spph_vendors && d.spph_vendors.length) html += `<div><strong>Vendor SPPH:</strong> ${d.spph_vendors.map(v => escapedHtml(v)).join(', ')}</div>`;
                        if (d.spph_pic) html += `<div><strong>PIC SPPH:</strong> ${escapedHtml(d.spph_pic)}</div>`;
                        if (d.spph_items && d.spph_items.length) html += `<div><strong>Item SPPH:</strong> ${d.spph_items.length} item siap ditarik otomatis ke SP</div>`;
                        if (d.warnings && d.warnings.length) html += `<div class="text-amber-600 dark:text-amber-400">⚠️ ${d.warnings.map(warning => escapedHtml(warning)).join(', ')}</div>`;
                        $content.html(html);
                        renderSpphVendorRecommendation(vendorPrefix, d.spph_vendors || [], d.spph_nomor || null);
                        syncSpAllocationItemsAfterAutofill(vendorPrefix, d.package_items || [], $sel, selectionKey);
                        applySpphAutoFill(vendorPrefix, d);
                        applyPpbjDescription($deskripsi, $badge, d);
                        if (d.total_sebelum_ppn) {
                            const $nilaiPr = selector === '.sp-ppbj-select' ? $('#nilaiPrInput') : $('#editNilaiPr');
                            const $nilaiPrBadge = selector === '.sp-ppbj-select' ? $('#addNilaiPrBadge') : $('#editNilaiPrBadge');
                            if ($nilaiPr.length) {
                                $nilaiPr.val(formatRupiahFromNumber(d.total_sebelum_ppn));
                                showDeskBadge($nilaiPrBadge, 'Rp ' + number_format_dots(d.total_sebelum_ppn));
                            }
                        } else {
                            const $npb = selector === '.sp-ppbj-select' ? $('#addNilaiPrBadge') : $('#editNilaiPrBadge');
                            if ($npb) $npb.addClass('hidden').html('');
                            const $npInput = selector === '.sp-ppbj-select' ? $('#nilaiPrInput') : $('#editNilaiPr');
                            if ($npInput && !d.total_sebelum_ppn) $npInput.val('');
                        }
                    } else if (d.status === 'already_linked') {
                        $status.html(`<span class="text-amber-600 dark:text-amber-400">⚠️ ${escapedHtml(d.message)}</span>`);
                        $info.removeClass('hidden');
                        let linkedHtml = renderPpbjPackageSummary(d);
                        if (d.spph_nomor) linkedHtml += `<div><strong>SPPH:</strong> <span class="font-mono">${escapedHtml(d.spph_nomor)}</span></div>`;
                        if (d.spph_vendors && d.spph_vendors.length) linkedHtml += `<div><strong>Vendor SPPH:</strong> ${d.spph_vendors.map(v => escapedHtml(v)).join(', ')}</div>`;
                        if (d.spph_pic) linkedHtml += `<div><strong>PIC SPPH:</strong> ${escapedHtml(d.spph_pic)}</div>`;
                        if (d.spph_items && d.spph_items.length) linkedHtml += `<div><strong>Item SPPH:</strong> ${d.spph_items.length} item siap ditarik otomatis ke SP</div>`;
                        $content.html(linkedHtml);
                        renderSpphVendorRecommendation(vendorPrefix, d.spph_vendors || [], d.spph_nomor || null);
                        syncSpAllocationItemsAfterAutofill(vendorPrefix, d.package_items || [], $sel, selectionKey);
                        applySpphAutoFill(vendorPrefix, d);
                        if (!linkedHtml) $info.addClass('hidden');
                        applyPpbjDescription($deskripsi, $badge, d);
                        if (d.total_sebelum_ppn) {
                            const $nilaiPr = selector === '.sp-ppbj-select' ? $('#nilaiPrInput') : $('#editNilaiPr');
                            const $nilaiPrBadge = selector === '.sp-ppbj-select' ? $('#addNilaiPrBadge') : $('#editNilaiPrBadge');
                            if ($nilaiPr.length) {
                                $nilaiPr.val(formatRupiahFromNumber(d.total_sebelum_ppn));
                                showDeskBadge($nilaiPrBadge, 'Rp ' + number_format_dots(d.total_sebelum_ppn));
                            }
                        } else {
                            const $npb = selector === '.sp-ppbj-select' ? $('#addNilaiPrBadge') : $('#editNilaiPrBadge');
                            if ($npb) $npb.addClass('hidden').html('');
                            const $npInput = selector === '.sp-ppbj-select' ? $('#nilaiPrInput') : $('#editNilaiPr');
                            if ($npInput && !d.total_sebelum_ppn) $npInput.val('');
                        }
                    } else if (d.status === 'cancelled') {
                        $status.html(`<span class="text-red-600 dark:text-red-400">❌ ${escapedHtml(d.message)}</span>`); $info.addClass('hidden');
                        renderSpphVendorRecommendation(vendorPrefix, [], null);
                        setSpAllocationItems(vendorPrefix, []);
                    } else { $status.html('<span class="text-blue-600">📝 Manual</span>'); $info.addClass('hidden'); if ($badge) $badge.addClass('hidden').html(''); renderSpphVendorRecommendation(vendorPrefix, [], null); }
                }).fail((xhr, status) => {
                    if (status === 'abort' || requestId !== requestSerial) return;
                    const latestRawValue = $sel.val();
                    const latestValues = Array.isArray(latestRawValue) ? latestRawValue.filter(Boolean) : (latestRawValue ? [latestRawValue] : []);
                    const isActiveMode = vendorPrefix === 'edit' ? currentEditPrMode === 'ppbj' : currentPrMode === 'ppbj';
                    if (JSON.stringify(latestValues) !== selectionKey || !isActiveMode) return;
                    $status.text(status === 'timeout' ? 'Pemeriksaan PPBJ terlalu lama. Silakan coba lagi.' : 'PPBJ belum dapat diperiksa. Periksa koneksi lalu coba lagi.');
                    appendSpLookupRetry($status[0], () => $sel.trigger('change'));
                    $info.addClass('hidden');
                    renderSpphVendorRecommendation(vendorPrefix, [], null);
                    setSpAllocationItems(vendorPrefix, []);
                });
            });
        }

        function showDeskBadge($b, uraian, existing) {
            if (!$b) return;
            const t = uraian.length > 50 ? uraian.substring(0, 50) + '...' : uraian;
            const l = existing ? 'ℹ️ Deskripsi sudah ada' : '✨ Auto-filled dari PPBJ';
            $b.html(`<span class="deskripsi-autofill-badge"><span>${l}: "${escapedHtml(t)}"</span><button type="button" onclick="$(this).closest('.deskripsi-autofill-badge').remove()" title="Hapus">✕</button></span>`).removeClass('hidden');
        }
        function escapedHtml(s) { return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

        function renderPpbjPackageSummary(data) {
            const items = Array.isArray(data.package_items) ? data.package_items : [];
            if (!items.length) {
                let html = `<div><strong>Uraian:</strong> ${escapedHtml(data.uraian || '-')}</div>`;
                if (data.portofolio) html += `<div><strong>Portofolio:</strong> ${escapedHtml(data.portofolio)}</div>`;
                if (data.buyer) html += `<div><strong>Buyer:</strong> ${escapedHtml(data.buyer)}</div>`;
                return html;
            }

            let html = `<div class="rounded-xl border border-blue-200 bg-blue-50/80 p-3 dark:border-blue-800 dark:bg-blue-950/30">` +
                `<div class="mb-2 flex flex-wrap items-center justify-between gap-2">` +
                `<strong>Paket ${items.length} PPBJ</strong>` +
                `<span class="rounded-full bg-blue-600 px-2.5 py-1 text-xs font-bold text-white">Total estimasi Rp ${number_format_dots(data.total_sebelum_ppn || 0)}</span>` +
                `</div><div class="space-y-2">`;

            items.forEach((item, index) => {
                html += `<div class="rounded-lg border border-blue-100 bg-white/90 p-2 dark:border-slate-700 dark:bg-slate-900/70">` +
                    `<div class="font-mono text-xs font-bold text-blue-700 dark:text-blue-300">${index + 1}. ${escapedHtml(item.ppbj_no)}</div>` +
                    `<div class="text-xs text-slate-700 dark:text-slate-200">${escapedHtml(item.uraian || 'Tanpa uraian')}</div>` +
                    `<div class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">${escapedHtml(item.portofolio || 'Tanpa portofolio')} · ${escapedHtml(item.buyer || 'Buyer belum ditentukan')} · Rp ${number_format_dots(item.nilai || 0)}</div>` +
                    `</div>`;
            });

            return html + `</div><div class="mt-2 text-[11px] font-semibold text-blue-700 dark:text-blue-300">PPBJ pertama menjadi referensi utama dokumen.</div></div>`;
        }

        function applyPpbjDescription($field, $badge, data) {
            if (!$field || !$field.length) return;
            const candidate = String(data.merged_description || data.uraian || '').trim();
            if (!candidate) return;

            const current = String($field.val() || '').trim();
            const previousAutoValue = String($field.data('ppbjAutoValue') || '').trim();
            if (!current || current === previousAutoValue) {
                $field.val(candidate).data('ppbjAutoValue', candidate);
                showDeskBadge($badge, candidate);
            } else {
                showDeskBadge($badge, candidate, true);
            }
        }

        const spphVendorState = {
            add: { vendors: [], spphNomor: null },
            edit: { vendors: [], spphNomor: null }
        };

        function normalizeVendorName(value) {
            return String(value || '').toLowerCase().replace(/\s+/g, ' ').trim();
        }

        function getSelectedVendorForPrefix(prefix) {
            return prefix === 'edit' ? ($('#editVendorSp').val() || '') : ($('#vendorSelectSp').val() || '');
        }

        function getVendorRecommendationTarget(prefix) {
            return prefix === 'edit' ? $('#editSpphVendorRecommendation') : $('#addSpphVendorRecommendation');
        }

        function selectRecommendedSpphVendor(prefix, vendor) {
            const selector = prefix === 'edit' ? '#editVendorSp' : '#vendorSelectSp';
            const $select = $(selector);
            let vendorOptionExists = false;
            $select.find('option').each(function () {
                if (String(this.value) === String(vendor)) vendorOptionExists = true;
            });

            if (!vendorOptionExists) {
                const marker = prefix === 'edit' ? null : $select.find('option[value="__tambah__"]');
                const option = new Option(vendor, vendor, true, true);
                if (marker && marker.length) marker.before(option); else $select.append(option);
            }
            $select.val(vendor).trigger('change');
            const input = document.getElementById(prefix === 'edit' ? 'editVendorMismatchConfirmed' : 'addVendorMismatchConfirmed');
            if (input) input.value = '0';
        }

        function ensureSelectHasValue(selector, value) {
            const cleanValue = String(value || '').trim();
            if (!cleanValue) return;

            const $select = $(selector);
            if (!$select.length) return;

            let exists = false;
            $select.find('option').each(function () {
                if (String(this.value) === cleanValue) exists = true;
            });

            if (!exists) {
                $select.append(new Option(cleanValue, cleanValue, false, false));
            }

            $select.val(cleanValue).trigger('change');
        }

        function autoFillPicFromSpph(prefix, pic) {
            const cleanPic = String(pic || '').trim();
            if (!cleanPic) return;
            ensureSelectHasValue(prefix === 'edit' ? '#editPicSp' : '.pic-select-sp', cleanPic);
        }

        function autoFillVendorFromSpph(prefix, vendors) {
            const cleanVendors = Array.isArray(vendors)
                ? vendors.map(v => String(v || '').trim()).filter(Boolean)
                : [];

            if (cleanVendors.length === 1) {
                selectRecommendedSpphVendor(prefix, cleanVendors[0]);
            }
        }

        function hasMeaningfulSpItems(mode) {
            const wrapper = document.getElementById(mode === 'edit' ? 'editRows' : 'addRows');
            if (!wrapper) return false;

            return Array.from(wrapper.querySelectorAll('.item-row')).some(row => {
                const editor = row.querySelector('.rt-editor');
                const editorText = (editor?.innerText || '').trim();
                const editorHtml = (editor?.innerHTML || '')
                    .replace(/<br\s*\/?>/gi, '')
                    .replace(/&nbsp;/g, '')
                    .trim();
                const satuan = row.querySelector('select[name$="[satuan]"]')?.value || '';
                const jumlah = row.querySelector('input[name$="[jumlah]"]')?.value || '';
                const harga = row.querySelector('input[name$="[harga_satuan]"]')?.value || '';

                return Boolean(editorText || editorHtml || satuan || jumlah || harga);
            });
        }

        function resetSpItemsForPr(mode) {
            const wrapper = document.getElementById(mode === 'edit' ? 'editRows' : 'addRows');
            if (!wrapper) return;

            wrapper.innerHTML = '';
            addRow(mode, null);
            updateGrandTotal(mode);
        }

        function autoFillItemsFromSpph(mode, items, forceSync = false) {
            const rows = Array.isArray(items)
                ? items.filter(item => item && (item.nama_barang || item.satuan || item.jumlah))
                : [];
            const wrapper = document.getElementById(mode === 'edit' ? 'editRows' : 'addRows');

            if (!wrapper) return;

            if (!rows.length) {
                if (forceSync) resetSpItemsForPr(mode);
                return;
            }

            if (!forceSync && hasMeaningfulSpItems(mode)) return;

            wrapper.innerHTML = '';
            rows.forEach(item => addRow(mode, {
                nama_barang: item.nama_barang || '',
                satuan: item.satuan || '',
                jumlah: item.jumlah || '',
                harga_satuan: item.harga_satuan || '',
                subtotal: item.subtotal || 0
            }));
            syncSingleItemPriceFromNilaiSp(mode, true);
            updateGrandTotal(mode);
        }

        function applySpphAutoFill(prefix, data) {
            const mode = prefix === 'edit' ? 'edit' : 'add';
            autoFillPicFromSpph(prefix, data?.spph_pic);
            autoFillVendorFromSpph(prefix, data?.spph_vendors || []);
            autoFillItemsFromSpph(mode, data?.spph_items || [], true);
        }

        function renderSpphVendorRecommendation(prefix, vendors, spphNomor) {
            const $box = getVendorRecommendationTarget(prefix);
            spphVendorState[prefix] = {
                vendors: Array.isArray(vendors) ? vendors.filter(Boolean) : [],
                spphNomor: spphNomor || null
            };
            const input = document.getElementById(prefix === 'edit' ? 'editVendorMismatchConfirmed' : 'addVendorMismatchConfirmed');
            if (input) input.value = '0';

            if (!$box.length || !spphVendorState[prefix].vendors.length) {
                $box.addClass('hidden').html('');
                return;
            }

            const selected = normalizeVendorName(getSelectedVendorForPrefix(prefix));
            const isMatched = selected && spphVendorState[prefix].vendors.some(v => normalizeVendorName(v) === selected);
            const badgeClass = isMatched
                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-100'
                : selected
                    ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-100'
                    : 'border-sky-200 bg-sky-50 text-sky-900 dark:border-sky-700 dark:bg-sky-900/30 dark:text-sky-100';

            const vendorButtons = spphVendorState[prefix].vendors.map(v => `
                <button type="button"
                    data-spph-vendor="${escapedHtml(v)}"
                    data-spph-prefix="${prefix}"
                    class="rounded-full border border-current/20 bg-white/70 dark:bg-slate-950/30 px-2.5 py-1 text-[11px] font-extrabold hover:scale-[1.02] transition">
                    ${escapedHtml(v)}
                </button>
            `).join('');

            $box.removeClass('hidden').html(`
                <div class="rounded-2xl border ${badgeClass} p-3 shadow-sm">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <div class="text-xs font-black uppercase tracking-wide">Rekomendasi vendor dari SPPH</div>
                            <div class="mt-0.5 text-[11px] font-semibold opacity-80">
                                ${spphNomor ? `SPPH: <span class="font-mono">${escapedHtml(spphNomor)}</span>` : 'Vendor ini tercatat pada SPPH terkait.'}
                            </div>
                        </div>
                        <span class="rounded-full px-2 py-1 text-[10px] font-black ${isMatched ? 'bg-emerald-600 text-white' : selected ? 'bg-amber-500 text-white' : 'bg-sky-600 text-white'}">
                            ${isMatched ? 'Sesuai' : selected ? 'Perlu konfirmasi' : 'Pilih salah satu'}
                        </span>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-1.5">${vendorButtons}</div>
                    ${selected && !isMatched ? '<div class="mt-2 text-[11px] font-bold">Vendor yang dipilih berbeda dari SPPH. Sistem akan minta konfirmasi sebelum disimpan.</div>' : ''}
                </div>
            `);
        }

        function updateSpphVendorRecommendation(prefix) {
            renderSpphVendorRecommendation(prefix, spphVendorState[prefix].vendors, spphVendorState[prefix].spphNomor);
        }

        function confirmVendorMismatchBeforeSubmit(prefix, form, event) {
            const state = spphVendorState[prefix] || { vendors: [] };
            if (!state.vendors || !state.vendors.length) return false;
            const input = document.getElementById(prefix === 'edit' ? 'editVendorMismatchConfirmed' : 'addVendorMismatchConfirmed');
            if (input && input.value === '1') return false;

            const selectedVendor = getSelectedVendorForPrefix(prefix);
            const isMatched = state.vendors.some(v => normalizeVendorName(v) === normalizeVendorName(selectedVendor));
            if (!selectedVendor || isMatched) return false;

            event.preventDefault();
            Swal.fire({
                icon: 'warning',
                title: 'Vendor berbeda dari SPPH',
                html: `
                    <div class="text-left text-sm leading-relaxed">
                        <p class="mb-2">Vendor yang dipilih: <strong>${escapedHtml(selectedVendor)}</strong></p>
                        <p class="mb-2">Vendor pada SPPH ${state.spphNomor ? `<strong>${escapedHtml(state.spphNomor)}</strong>` : 'terkait'}:</p>
                        <ul class="list-disc pl-5">${state.vendors.map(v => `<li><strong>${escapedHtml(v)}</strong></li>`).join('')}</ul>
                        <p class="mt-3">Apakah Anda yakin tetap memilih vendor yang berbeda?</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Ya, tetap simpan',
                cancelButtonText: 'Pilih ulang vendor',
                confirmButtonColor: '#f59e0b',
                background: document.documentElement.classList.contains('dark') ? '#0f172a' : '#fff',
                color: document.documentElement.classList.contains('dark') ? '#f8fafc' : '#111827'
            }).then(result => {
                if (result.isConfirmed) {
                    if (input) input.value = '1';
                    form.requestSubmit();
                }
            });
            return true;
        }

        // ═══════════════════════════════════════
        // FILTER HELPERS
        // ═══════════════════════════════════════
        function getFilterParams() { const p = new URLSearchParams(); const q = document.getElementById('searchInput').value.trim(); const pic = document.getElementById('filterPic').value; const d = document.getElementById('dariInput').value; const s = document.getElementById('sampaiInput').value; if (q) p.set('search', q); if (pic) p.set('pic', pic); if (d) p.set('dari', d); if (s) p.set('sampai', s); if (ORACLE_MODE_SP) p.set('mode', 'oracle'); return p.toString(); }
        function doSearch() { window.ProcurementFilters.navigate('/sp', getFilterParams()); }
        function doExport() { window.ProcurementFilters.navigate('/sp/export', getFilterParams()); }
        function clearSearch() { window.ProcurementFilters.clear('searchInput'); }
        function clearPic() { window.ProcurementFilters.clear('filterPic'); }
        function clearDate() { window.ProcurementFilters.clear(['dariInput', 'sampaiInput']); }
        function setQuickDate(t) { const dr = document.getElementById('dariInput'), sp = document.getElementById('sampaiInput'), n = new Date(), y = n.getFullYear(), m = String(n.getMonth() + 1).padStart(2, '0'), d = String(n.getDate()).padStart(2, '0'); if (t === 'today') { dr.value = `${y}-${m}-${d}`; sp.value = `${y}-${m}-${d}`; } else if (t === 'month') { dr.value = `${y}-${m}-01`; sp.value = `${y}-${m}-${new Date(y, n.getMonth() + 1, 0).getDate()}`; } else if (t === 'year') { dr.value = `${y}-01-01`; sp.value = `${y}-12-31`; } window.ProcurementFilters.markDirty(); }
        function resetFilters() { window.ProcurementFilters.reset(); }

        // ═══════════════════════════════════════
        // BACKGROUND DATA AND PRESENCE
        // ═══════════════════════════════════════
        /* BEGIN SP BACKGROUND */
        const spBackground = {
            data: { key: 'background:data', interval: 45000, timer: null, lease: null, failures: 0 },
            presence: { key: 'background:presence', interval: 60000, timer: null, lease: null, failures: 0 }
        };
        let spBackgroundActive = true, spBackgroundDenied = false, spUpdateCount = 0, spInitialFilters = null;
        const spHeartbeat = { timer: null, lease: null, desired: null };

        function spBackgroundAllowed(state) {
            return spBackgroundActive && !spBackgroundDenied && !document.hidden &&
                (state !== spBackground.data || (IS_FIRST_PAGE && !HAS_FILTER));
        }
        function scheduleSpBackground(state, delay = state.interval) {
            clearTimeout(state.timer); state.timer = null;
            if (!spBackgroundAllowed(state) || state.lease) return;
            state.timer = setTimeout(() => {
                state.timer = null;
                if (state === spBackground.data) pollNow(); else pollPresence();
            }, delay);
        }
        async function runSpBackground(state, url, apply) {
            if (!spBackgroundAllowed(state) || state.lease) return;
            clearTimeout(state.timer); state.timer = null;
            const lease = {}; state.lease = lease;
            try {
                const data = await readSpLookup(state.key, url);
                if (state.lease !== lease || !spBackgroundAllowed(state)) return;
                apply(data); state.failures = 0;
            } catch (error) {
                if (state.lease !== lease) return;
                if ([401, 403, 419].includes(error.status)) {
                    spBackgroundDenied = true;
                    pauseSpBackground();
                    return;
                }
                if (error.name !== 'AbortError') state.failures = Math.min(state.failures + 1, 3);
            } finally {
                if (state.lease === lease) {
                    state.lease = null;
                    scheduleSpBackground(state, Math.min(300000, state.interval * (2 ** state.failures)));
                }
            }
        }
        function pauseSpBackground() {
            for (const state of Object.values(spBackground)) {
                clearTimeout(state.timer); state.timer = null;
                state.lease = null; cancelSpLookup(state.key);
            }
        }
        function resumeSpBackground(initial = false) {
            scheduleSpBackground(spBackground.data);
            scheduleSpBackground(spBackground.presence, initial ? 12000 : 60000);
        }
        async function pollPresence() {
            return runSpBackground(spBackground.presence, PRESENCE_URL, data => {
                if (!Array.isArray(data?.users) || data.users.some(user => typeof user?.name !== 'string')) throw new Error('Invalid presence');
                const bar = document.getElementById('presenceBar'), text = document.getElementById('presenceText');
                if (!bar || !text) return;
                text.textContent = data.users.length ? data.users.slice(0, 20).map(user => user.name).join(', ') + ' sedang menambahkan SP...' : '';
                bar.classList.toggle('hidden', data.users.length === 0);
            });
        }
        async function pollNow() {
            const url = new URL(POLL_URL_SP, window.location.origin);
            url.searchParams.set('last_id', String(lastIdSp));
            url.searchParams.set('summary', '1');
            if (ORACLE_MODE_SP) url.searchParams.set('mode', 'oracle');
            return runSpBackground(spBackground.data, url.href, data => {
                if (!Array.isArray(data?.rows) || data.rows.length > 50 || data.rows.some(row => !Number.isSafeInteger(row?.id) || row.id <= 0)) throw new Error('Invalid SP update');
                const ids = [...new Set(data.rows.map(row => row.id))].filter(id => id > lastIdSp);
                if (!ids.length) return;
                lastIdSp = Math.max(lastIdSp, ...ids);
                spUpdateCount = Math.min(1000, spUpdateCount + ids.length);
                const banner = document.getElementById('spUpdates'), text = document.getElementById('spUpdatesText');
                if (!banner || !text) return;
                text.textContent = `${spUpdateCount >= 1000 ? '1000+' : spUpdateCount} SP baru tersedia. Muat ulang untuk melihat data dan seluruh tombol aksinya.`;
                banner.classList.remove('hidden');
            });
        }
        function refreshSpList() {
            const hint = document.getElementById('spUpdatesHint');
            if (modalOpen || spInlineVendorOperation || secureDeleteSearchSnapshot !== null ||
                document.querySelector('[data-procurement-saving="true"]') || window.Swal?.isVisible()) {
                if (hint) hint.textContent = 'Selesaikan atau tutup formulir dan dialog yang sedang terbuka sebelum memuat ulang.';
                return;
            }
            if (spInitialFilters !== null && getFilterParams() !== spInitialFilters) {
                if (hint) hint.textContent = 'Filter telah diubah. Klik Terapkan Filter agar pilihan Anda ikut digunakan.';
                return;
            }
            window.location.reload();
        }

        // Presence is ephemeral: serialize start/stop and bound even a stalled body.
        async function sendPresence(action) {
            spHeartbeat.desired = action;
            clearTimeout(spHeartbeat.timer); spHeartbeat.timer = null;
            if (spHeartbeat.lease || !spBackgroundActive || spBackgroundDenied || (document.hidden && action === PRESENCE_START)) return;
            const controller = new AbortController(), lease = { controller };
            spHeartbeat.lease = lease;
            let timeout;
            try {
                const response = await Promise.race([
                    fetch(action, { method: 'POST', signal: controller.signal, credentials: 'same-origin', cache: 'no-store',
                        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json' } }),
                    new Promise((resolve, reject) => { timeout = setTimeout(() => { controller.abort(); reject(new Error('Presence timeout')); }, 10000); })
                ]);
                if ([401, 403, 419].includes(response.status) || response.redirected) {
                    spBackgroundDenied = true; pauseSpBackground();
                }
            } catch { /* Presence expires on the server; never block a business form. */ }
            finally {
                clearTimeout(timeout);
                if (spHeartbeat.lease === lease) {
                    spHeartbeat.lease = null;
                    if (spHeartbeat.desired !== action) sendPresence(spHeartbeat.desired);
                    else if (action === PRESENCE_START && modalOpen && !document.hidden && spBackgroundActive && !spBackgroundDenied) {
                        spHeartbeat.timer = setTimeout(() => sendPresence(PRESENCE_START), 15000);
                    }
                }
            }
        }
        function startHeartbeat() { sendPresence(PRESENCE_START); }
        function stopHeartbeat() { sendPresence(PRESENCE_STOP); }
        function initializeSpBackground() {
            spInitialFilters = getFilterParams();
            resumeSpBackground(true);
            document.addEventListener('visibilitychange', () => {
                if (document.hidden) { pauseSpBackground(); if (modalOpen) stopHeartbeat(); }
                else { resumeSpBackground(); if (modalOpen) startHeartbeat(); }
            });
            window.addEventListener('pagehide', () => {
                spBackgroundActive = false; pauseSpBackground();
                clearTimeout(spHeartbeat.timer); spHeartbeat.timer = null;
                spHeartbeat.desired = PRESENCE_STOP;
                spHeartbeat.lease?.controller.abort();
                if (modalOpen) {
                    const fd = new FormData(); fd.append('_token', document.querySelector('meta[name="csrf-token"]').content);
                    navigator.sendBeacon(PRESENCE_STOP, fd);
                }
            });
            window.addEventListener('pageshow', event => {
                if (!event.persisted) return;
                spBackgroundActive = true; resumeSpBackground();
                if (modalOpen && !document.hidden) startHeartbeat();
            });
        }
        /* END SP BACKGROUND */

        // ═══════════════════════════════════════
        // MODAL
        // ═══════════════════════════════════════
        function resetModalScroll(id, focusSelector = null) {
            const modal = document.getElementById(id);
            if (!modal) return;

            const moveToTop = () => {
                modal.scrollTop = 0;
                const scrollArea = id === 'addModal'
                    ? document.getElementById('addModalScrollArea')
                    : modal.querySelector('.overflow-y-auto');
                if (scrollArea) {
                    scrollArea.scrollTop = 0;
                    scrollArea.scrollLeft = 0;
                    scrollArea.scrollTo({ top: 0, left: 0, behavior: 'auto' });
                }
            };

            moveToTop();
            requestAnimationFrame(() => {
                moveToTop();
                requestAnimationFrame(moveToTop);
            });
            setTimeout(moveToTop, 100);

            if (focusSelector) {
                const focusTarget = modal.querySelector(focusSelector);
                if (focusTarget) {
                    try {
                        focusTarget.focus({ preventScroll: true });
                    } catch {
                        focusTarget.focus();
                        moveToTop();
                    }
                }
            }
        }

        function stabilizeAddModalAtTop() {
            const modal = document.getElementById('addModal');
            const scrollArea = document.getElementById('addModalScrollArea');
            if (!modal || !scrollArea) return;

            const active = document.activeElement;
            if (active && modal.contains(active) && active.id !== 'nomorSpInput') {
                active.blur();
            }

            [0, 40, 120, 250].forEach(delay => {
                setTimeout(() => resetModalScroll('addModal'), delay);
            });

            setTimeout(() => {
                resetModalScroll('addModal', '#nomorSpInput');
            }, 280);
        }

        // Dipanggil langsung oleh tombol Tambah SP. Jalur global ini sengaja tidak
        // bergantung pada urutan inisialisasi plugin di document.ready, sehingga
        // modal tetap dapat dibuka ketika salah satu plugin opsional gagal dimuat.
        window.openAddSpCreateModal = function () {
            if (spInlineVendorOperation) return;
            try {
                document.getElementById('tanggalSpInput').value = window.ProcurementFilters.today();
                document.getElementById('nomorSpInput').value = '';
                document.getElementById('nilaiSpInput').value = '';
                document.getElementById('nilaiPrInput').value = '';
                document.getElementById('addSph').value = '';
                document.getElementById('addTglSph').value = '';
                document.getElementById('addPromisedDate').value = '';
                document.getElementById('addRfq').value = '';
                document.getElementById('addNomorPemenang').value = '';
                document.getElementById('addTanggalPemenang').value = '';
                document.getElementById('addAwalKontrak').value = '';
                document.getElementById('addAkhirKontrak').value = '';
                document.getElementById('addBidangIpItu').value = '';
                document.getElementById('addPenandatanganSci').value = '';
                document.getElementById('addJabatanSci').value = '';
                updateJampelPreview('add');
                addIdx = 0;
                document.getElementById('addRows').innerHTML = '';
                document.getElementById('addSubtotalDisplay').style.display = 'none';
                document.getElementById('addItemCount').textContent = '0 item';
                $('#addModeGuardSp').addClass('hidden').html('');
                addRow('add');
                for (let k in rtSavedSel) { if (k.startsWith('rt-add-')) delete rtSavedSel[k]; }
                for (let k in sizeDebounce) { if (k.startsWith('rt-add-')) { clearTimeout(sizeDebounce[k]); delete sizeDebounce[k]; } }
                setStatus(document.getElementById('nomorSpInput'), document.getElementById('nomorStatusSp'), null, '');
                $('#addDeskripsi').val('');
                $('#addDeskripsiBadge').addClass('hidden').html('');
                $('#addNilaiPrBadge').addClass('hidden').html('');
                setPrMode('ppbj', true);
                $('#ppbjInfo').addClass('hidden');
                $('#ppbjStatus').html('');
                $('#nomorPrFinal').val('');
                $('#addVendorMismatchConfirmed').val('0');
                document.getElementById('newVendorBoxSp')?.classList.add('hidden');
                resetNewVendorForm();
                renderSpphVendorRecommendation('add', [], null);
                restoreSpModeDraftToAdd();
                updateOracleReadinessChecklist('add');
            } catch (error) {
                console.error('Gagal menyiapkan form Tambah SP:', error);
            }

            openModal('addModal');
            stabilizeAddModalAtTop();
            loadSuggestionsSp();
        };

        function openModal(id) {
            const modal = document.getElementById(id);
            if (!modal) return;

            modal.classList.remove('hidden');
            modal.classList.add('flex');
            resetModalScroll(id);

            document.body.style.overflow = 'hidden';
            modalOpen = true;
            startHeartbeat();
        }
        function closeModal(id) { if (id === 'addModal' && spInlineVendorOperation) return; cancelSpFormLookups(); document.getElementById(id).classList.add('hidden'); document.getElementById(id).classList.remove('flex'); document.body.style.overflow = ''; modalOpen = false; stopHeartbeat(); }
        function secureDeletePad(value) {
            return String(Math.max(0, Math.floor(Number(value) || 0))).padStart(2, '0');
        }

        function secureDeleteFormatDuration(seconds) {
            const safe = Math.max(0, Math.ceil(Number(seconds) || 0));
            return `${secureDeletePad(safe / 3600)}:${secureDeletePad((safe % 3600) / 60)}:${secureDeletePad(safe % 60)}`;
        }

        function secureDeleteFormatDateTime(date) {
            return new Intl.DateTimeFormat('id-ID', {
                weekday: 'long',
                day: '2-digit',
                month: 'long',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
                timeZone: 'Asia/Jakarta'
            }).format(date).replace(/\./g, ':');
        }

        function secureDeleteEscapeHtml(value) {
            return String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        function showSecureDeleteLockCountdown(message, retryAfter, lockedUntil = null) {
            const targetTime = lockedUntil ? new Date(lockedUntil).getTime() : Date.now() + (Number(retryAfter || 900) * 1000);

            Swal.fire({
                icon: 'error',
                title: 'Aksi dikunci sementara',
                html: `
                    <p class="text-sm leading-relaxed mb-4">${secureDeleteEscapeHtml(message || 'Terlalu banyak percobaan password salah.')}</p>
                    <div id="secureDeleteCountdown" class="secure-delete-countdown">00:15:00</div>
                    <p class="mt-3 text-xs font-semibold opacity-90">Waktu tersisa sebelum tombol hapus bisa dicoba lagi.</p>
                    <div id="secureDeleteUnlockAt" class="secure-delete-time-pill mt-3"></div>
                `,
                confirmButtonText: 'Saya mengerti',
                confirmButtonColor: '#ef4444',
                customClass: { popup: 'secure-delete-popup' },
                didOpen: () => {
                    const countdown = document.getElementById('secureDeleteCountdown');
                    const unlockAt = document.getElementById('secureDeleteUnlockAt');
                    const render = () => {
                        const remaining = Math.max(0, Math.ceil((targetTime - Date.now()) / 1000));
                        if (countdown) countdown.textContent = secureDeleteFormatDuration(remaining);
                        if (unlockAt) unlockAt.textContent = `Bisa dicoba lagi: ${secureDeleteFormatDateTime(new Date(targetTime))} WIB`;
                    };
                    render();
                    const timer = setInterval(render, 1000);
                    Swal.getPopup().dataset.secureDeleteTimer = timer;
                },
                willClose: () => {
                    const timer = Swal.getPopup()?.dataset?.secureDeleteTimer;
                    if (timer) clearInterval(Number(timer));
                }
            });
        }

        async function showLockedEditInfo(label, nomor, pic) {
            const safeNomor = nomor || '-';
            const safePic = pic || '-';
            const followUpText = `Mohon bantuan update ${label} ${safeNomor}. Data ini terkunci karena hanya pembuat/PIC (${safePic}) yang bisa melakukan edit demi menjaga audit trail.`;

            const result = await Swal.fire({
                icon: 'info',
                title: `Edit ${label} terkunci`,
                html: `
                    <div class="text-left space-y-3">
                        <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-blue-900">
                            <div class="text-xs font-bold uppercase tracking-wide text-blue-600">Data</div>
                            <div class="mt-1 font-semibold">${secureDeleteEscapeHtml(safeNomor)}</div>
                        </div>
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-900">
                            <div class="text-xs font-bold uppercase tracking-wide text-amber-600">PIC / Pemilik data</div>
                            <div class="mt-1 font-semibold">${secureDeleteEscapeHtml(safePic)}</div>
                        </div>
                        <p class="text-sm leading-relaxed text-slate-600">
                            Untuk menjaga audit trail, edit hanya bisa dilakukan oleh pembuat data
                            atau user yang identitasnya cocok dengan PIC. Jika perlu perubahan,
                            follow up ke PIC/pembuat data agar riwayat tetap aman.
                        </p>
                    </div>
                `,
                confirmButtonText: 'Mengerti',
                showDenyButton: true,
                denyButtonText: 'Copy info follow up',
                confirmButtonColor: '#2563eb',
                denyButtonColor: '#0f172a',
                customClass: {
                    popup: 'rounded-3xl',
                    confirmButton: 'rounded-xl px-5 py-2.5 font-bold',
                    denyButton: 'rounded-xl px-5 py-2.5 font-bold'
                }
            });

            if (result.isDenied) {
                await navigator.clipboard.writeText(followUpText);
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Info follow up disalin',
                    showConfirmButton: false,
                    timer: 1800
                });
            }
        }

        async function secureDeleteRecord(label, nomor, url) {
            const operation = window.ProcurementArchive?.begin('sp', url);
            if (!operation) {
                if (!window.ProcurementArchive) await Swal.fire({icon: 'warning', title: 'Formulir perlu diperbarui', text: 'Muat ulang halaman sebelum memindahkan dokumen.'});
                return;
            }
            try {
                if (!await window.ProcurementReview.confirmDelete('sp', url) || !operation.current) return;
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || SP_PAGE_CONFIG.csrfToken || '';
                const searchInput = document.getElementById('searchInput'), savedSearch = searchInput?.value || '';
                secureDeleteSearchSnapshot = savedSearch;
                clearTimeout(searchTimer); document.getElementById('searchSpinner')?.classList.add('hidden');
                operation.onRelease(() => {
                    clearTimeout(searchTimer);
                    if (searchInput) searchInput.value = savedSearch;
                    document.getElementById('searchSpinner')?.classList.add('hidden'); secureDeleteSearchSnapshot = null;
                });
                let closed = false;
                const result = await Swal.fire({
                    icon: 'warning', titleText: 'Pindahkan ' + label + ' ke Sampah?',
                html: `
                    <div class="secure-delete-stack">
                    <div class="secure-delete-danger">
                        <div class="secure-delete-danger-title">⚠️ Data: ${secureDeleteEscapeHtml(nomor)}</div>
                        <p>Dokumen disembunyikan dari daftar aktif, tetapi relasi PR dan riwayat tetap aman serta dapat dipulihkan.</p>
                    </div>
                    <div class="secure-delete-warning">
                        <div class="secure-delete-warning-title">🔐 Verifikasi password</div>
                        <p>Masukkan <strong>password pembuat ${label}</strong>. Untuk data lama tanpa catatan pembuat, gunakan password user yang sedang login.</p>
                    </div>
                    <div class="secure-delete-input-wrap">
                    <label class="secure-delete-password-label" for="secureDeletePassword">Password pembuat ${label}</label>
                    <div class="secure-delete-password-field">
                        <input id="secureDeletePassword" name="secure_delete_verification_password" type="password"
                            autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-bwignore="true"
                            class="swal2-input" placeholder="Masukkan password pembuat ${label}">
                        <button type="button" id="secureDeleteToggle" class="secure-delete-toggle">Lihat</button>
                    </div>
                    <div class="secure-delete-input-wrap">
                        <label class="secure-delete-password-label" for="secureDeleteReason">Alasan (opsional)</label>
                        <input id="secureDeleteReason" name="secure_delete_reason" type="text" autocomplete="off"
                            data-lpignore="true" data-1p-ignore="true" data-bwignore="true"
                            class="swal2-input" maxlength="500" placeholder="Contoh: salah nomor atau dokumen dibatalkan">
                    </div>
                    </div>
                    <div class="secure-delete-lock-preview"><p>Jika salah 3 kali, aksi hapus dikunci 15 menit untuk menjaga keamanan data.</p></div>
                    </div>
                `,
                    showCancelButton: true, confirmButtonText: 'Pindahkan ke Sampah', cancelButtonText: 'Batal',
                    confirmButtonColor: '#ef4444', cancelButtonColor: '#64748b', focusConfirm: false,
                    customClass: {popup: 'secure-delete-popup'}, showLoaderOnConfirm: true,
                didOpen: () => {
                    const input = document.getElementById('secureDeletePassword');
                    const toggle = document.getElementById('secureDeleteToggle');
                    input?.focus();
                    toggle?.addEventListener('click', () => {
                        input.type = input.type === 'password' ? 'text' : 'password';
                        toggle.textContent = input.type === 'password' ? 'Lihat' : 'Sembunyikan';
                    });
                },
                    willClose: () => { closed = true; operation.cancelRequest(); },
                    allowOutsideClick: () => !operation.busy, allowEscapeKey: () => !operation.busy,
                    preConfirm: async () => {
                        if (!operation.current || operation.busy || operation.uncertain || closed) return false;
                        const password = document.getElementById('secureDeletePassword')?.value || '';
                        const reason = document.getElementById('secureDeleteReason')?.value || '';
                        if (!password.trim() || Array.from(password).length > 255 || Array.from(reason).length > 500) {
                            Swal.showValidationMessage(!password.trim() ? 'Password wajib diisi.' : 'Password maksimal 255 karakter dan alasan maksimal 500 karakter.'); return false;
                        }
                        try {
                            const result = await operation.request({creator_password: password, archive_reason: reason}, csrf);
                            return operation.current && !closed ? result : false;
                        } catch (error) {
                            if (operation.current && !closed) window.ProcurementArchive.feedback(error, 'sp');
                            return false;
                        }
                    }
                });
                if (!operation.current || !result?.isConfirmed || !result.value) return;
                if (result.value.locked) { showSecureDeleteLockCountdown(result.value.data.message, result.value.data.retry_after, result.value.data.locked_until); return; }
                if (result.value.ok !== true) return;
                await Swal.fire({icon: 'success', titleText: label + ' dipindahkan', text: result.value.data.message || 'Dokumen berhasil dipindahkan ke Tempat Sampah.', timer: 1400, showConfirmButton: false, customClass: {popup: 'secure-delete-popup'}});
                if (!operation.current) return;
                const destination = ORACLE_MODE_SP ? SP_ORACLE_URL : SP_AUTO_URL;
                window.location.assign(destination || '/sp');
            } finally { operation.release(); }
        }

        document.getElementById('spBody').addEventListener('click', function (e) {
            const b = e.target.closest('.badge-sp');
            if (b) { navigator.clipboard.writeText(b.textContent.trim()); Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Nomor disalin!', showConfirmButton: false, timer: 1500, background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' }); }
        });

        // ═══════════════════════════════════════
        // RUPIAH FORMAT
        // ═══════════════════════════════════════
        function formatRupiah(v) { let n = v.replace(/\D/g, ''); if (n === '') return ''; n = n.replace(/^0+/, '') || '0'; return n.replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function stripRupiah(v) { return v.replace(/\./g, '') || ''; }
        function formatRupiahFromNumber(n) { if (!n || n === 0) return ''; return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function number_format_dots(n) { if (!n && n !== 0) return '-'; return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function initRupiahInput(id) { const el = document.getElementById(id); el.addEventListener('input', function () { const p = this.selectionStart, o = this.value.length; this.value = formatRupiah(this.value); this.setSelectionRange(p + this.value.length - o, p + this.value.length - o); }); el.addEventListener('paste', function () { setTimeout(() => { this.value = formatRupiah(this.value); }, 0); }); }

        function calculateJampelFromNilaiSpInput(inputId) {
            const el = document.getElementById(inputId);
            if (!el) return 0;
            const nilaiSp = parseFloat(stripRupiah(el.value || '0')) || 0;
            const totalDenganPpn = nilaiSp + (nilaiSp * 0.11);
            return Math.round(totalDenganPpn * 0.05);
        }

        function updateJampelPreview(prefix) {
            const inputId = prefix === 'edit' ? 'editNilaiSp' : 'nilaiSpInput';
            const previewId = prefix === 'edit' ? 'editJampelPreview' : 'addJampelPreview';
            const preview = document.getElementById(previewId);
            if (!preview) return;
            const jampel = calculateJampelFromNilaiSpInput(inputId);
            preview.value = jampel > 0 ? 'Rp ' + number_format_dots(jampel) : '';
        }

        function getSpModeGuardValue(prefix) {
            const inputId = prefix === 'edit' ? 'editNilaiSp' : 'nilaiSpInput';
            const rowsId = prefix === 'edit' ? 'editRows' : 'addRows';
            const inputValue = parseFloat(stripRupiah(document.getElementById(inputId)?.value || '0')) || 0;
            if (inputValue > 0) return inputValue;

            let itemsTotal = 0;
            document.getElementById(rowsId)?.querySelectorAll('.subtotal-value').forEach(el => {
                itemsTotal += parseFloat(el.textContent.replace(/[^\d]/g, '')) || 0;
            });
            return itemsTotal;
        }

        function isCalibrationSpDraft(prefix) {
            const isEdit = prefix === 'edit';
            const descId = isEdit ? 'editDeskripsiSp' : 'addDeskripsi';
            const rowsId = isEdit ? 'editRows' : 'addRows';
            const vendorSelect = document.getElementById(isEdit ? 'editVendorSp' : 'vendorSelectSp');
            const texts = [
                document.getElementById(descId)?.value || '',
                vendorSelect?.value || '',
                vendorSelect?.selectedOptions ? Array.from(vendorSelect.selectedOptions).map(option => option.textContent || '').join(' ') : ''
            ];

            document.getElementById(rowsId)?.querySelectorAll('.rt-editor').forEach(editor => {
                texts.push(editor.textContent || '');
            });

            return texts
                .join(' ')
                .toLowerCase()
                .match(/\b(kalibrasi|calibration|calibrate)\b/) !== null;
        }

        function updateSpModeGuard(prefix) {
            const box = document.getElementById(prefix === 'edit' ? 'editModeGuardSp' : 'addModeGuardSp');
            if (!box) return true;

            const value = getSpModeGuardValue(prefix);
            box.className = 'hidden mt-2 text-xs rounded-xl px-3 py-2 border';
            box.innerHTML = '';

            if (!value) return true;

            if (ORACLE_MODE_SP && value <= 50000000) {
                box.className = 'mt-2 text-xs rounded-xl px-3 py-2 border bg-red-50 dark:bg-red-900/25 border-red-200 dark:border-red-700 text-red-700 dark:text-red-200 font-semibold';
                box.innerHTML = '⚠️ Nilai SP harus di atas Rp50.000.000 karena Anda berada di mode Oracle ERP.';
                return false;
            }

            if (!ORACLE_MODE_SP && value > 50000000) {
                box.className = 'mt-2 text-xs rounded-xl px-3 py-2 border bg-amber-50 dark:bg-amber-900/25 border-amber-200 dark:border-amber-700 text-amber-800 dark:text-amber-200 font-semibold';
                box.innerHTML = '🕶️ Nilai SP di atas Rp50.000.000 harus dibuat lewat mode Oracle ERP agar tidak tercampur dengan penomoran otomatis.';
                return false;
            }

            if (ORACLE_MODE_SP) {
                box.className = 'mt-2 text-xs rounded-xl px-3 py-2 border bg-emerald-50 dark:bg-emerald-900/25 border-emerald-200 dark:border-emerald-700 text-emerald-700 dark:text-emerald-200 font-semibold';
                box.innerHTML = '✅ Nilai sesuai untuk mode Oracle ERP.';
            }

            return true;
        }

        // ═══════════════════════════════════════
        // NOMOR CHECK
        // ═══════════════════════════════════════
        function setStatus(inputEl, statusEl, state, msg) { inputEl.classList.remove('nomor-input-ok', 'nomor-input-error', 'nomor-input-warn'); statusEl.innerHTML = ''; if (!msg) return; const i = { ok: '✅', duplicate: '❌', warn: '⚠️', checking: '🔄' }, c = { ok: 'nomor-status-ok', duplicate: 'nomor-status-error', warn: 'nomor-status-warn', checking: 'text-gray-400' }, b = { ok: 'nomor-input-ok', duplicate: 'nomor-input-error', warn: 'nomor-input-warn' }; if (b[state]) inputEl.classList.add(b[state]); statusEl.innerHTML = `<span class="${c[state] || ''}">${i[state] || ''} ${escapedHtml(msg)}</span>`; }

        const SP_MODE_DRAFT_KEY = 'simonpr_sp_mode_switch_draft';

        function isDarkModeActive() {
            return document.documentElement.classList.contains('dark');
        }

        function setSpModeGuardBox(box, type, title, body, actionLabel = null, actionMode = null, prefix = 'add') {
            const dark = isDarkModeActive();
            const palettes = {
                danger: {
                    bg: dark ? '#3f1218' : '#fff1f2',
                    border: dark ? '#f87171' : '#fecdd3',
                    title: dark ? '#ffffff' : '#881337',
                    body: dark ? '#fecaca' : '#be123c',
                    iconBg: '#dc2626',
                    buttonBg: '#dc2626',
                    buttonHover: '#b91c1c'
                },
                warning: {
                    bg: dark ? '#3b2a08' : '#fff7ed',
                    border: dark ? '#f59e0b' : '#fed7aa',
                    title: dark ? '#ffffff' : '#7c2d12',
                    body: dark ? '#fde68a' : '#9a3412',
                    iconBg: '#f59e0b',
                    buttonBg: '#f59e0b',
                    buttonHover: '#d97706'
                },
                success: {
                    bg: dark ? '#0f2f25' : '#ecfdf5',
                    border: dark ? '#34d399' : '#a7f3d0',
                    title: dark ? '#ffffff' : '#064e3b',
                    body: dark ? '#bbf7d0' : '#047857',
                    iconBg: '#059669',
                    buttonBg: '#059669',
                    buttonHover: '#047857'
                }
            };
            const palette = palettes[type] || palettes.warning;
            const actionHtml = actionLabel && actionMode
                ? `<button type="button" onclick="switchSpModeWithDraft('${prefix}', '${actionMode}')" class="mt-3 inline-flex items-center gap-2 rounded-xl px-3 py-2 text-[11px] font-extrabold shadow-sm transition text-white" style="background:${palette.buttonBg}" onmouseenter="this.style.background='${palette.buttonHover}'" onmouseleave="this.style.background='${palette.buttonBg}'">
                        <span>↗</span><span>${actionLabel}</span>
                   </button>`
                : '';

            box.className = 'mt-3 rounded-2xl border p-3 shadow-sm transition-all';
            box.style.background = palette.bg;
            box.style.borderColor = palette.border;
            box.style.color = palette.title;
            box.innerHTML = `
                <div class="flex gap-3">
                    <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-black text-white" style="background:${palette.iconBg}">${type === 'success' ? '✓' : '!'}</div>
                    <div class="min-w-0">
                        <div class="text-sm font-black leading-snug" style="color:${palette.title}">${title}</div>
                        <div class="mt-1 text-xs font-semibold leading-relaxed" style="color:${palette.body}">${body}</div>
                        ${actionHtml}
                    </div>
                </div>
            `;
        }

        function collectSpModeDraft(prefix) {
            const isEdit = prefix === 'edit';
            const val = id => document.getElementById(id)?.value || '';
            const selected = selector => $(selector).val() || '';

            return {
                expiresAt: Date.now() + (10 * 60 * 1000),
                nomor_pr: val(isEdit ? 'editNomorPrFinal' : 'nomorPrFinal') || val(isEdit ? 'editNomorPrManual' : 'nomorPrManual'),
                ppbj_id: selected(isEdit ? '#editPpbjSelect' : '#ppbjSelect'),
                tanggal_sp: val(isEdit ? 'editTanggalSp' : 'tanggalSpInput'),
                nilai_sp: val(isEdit ? 'editNilaiSp' : 'nilaiSpInput'),
                nilai_pr: val(isEdit ? 'editNilaiPr' : 'nilaiPrInput'),
                deskripsi: val(isEdit ? 'editDeskripsiSp' : 'addDeskripsi'),
                sph: val(isEdit ? 'editSph' : 'addSph'),
                tgl_sph: val(isEdit ? 'editTglSph' : 'addTglSph'),
                promised_date: val(isEdit ? 'editPromisedDate' : 'addPromisedDate'),
                rfq: val(isEdit ? 'editRfq' : 'addRfq'),
                nomor_pemenang: val(isEdit ? 'editNomorPemenang' : 'addNomorPemenang'),
                tanggal_pemenang: val(isEdit ? 'editTanggalPemenang' : 'addTanggalPemenang'),
                awal_kontrak: val(isEdit ? 'editAwalKontrak' : 'addAwalKontrak'),
                akhir_kontrak: val(isEdit ? 'editAkhirKontrak' : 'addAkhirKontrak'),
                bidang_ip_itu: val(isEdit ? 'editBidangIpItu' : 'addBidangIpItu'),
                penandatangan_sci: val(isEdit ? 'editPenandatanganSci' : 'addPenandatanganSci'),
                jabatan_sci: val(isEdit ? 'editJabatanSci' : 'addJabatanSci')
            };
        }

        function switchSpModeWithDraft(prefix, mode) {
            try {
                sessionStorage.setItem(SP_MODE_DRAFT_KEY, JSON.stringify(collectSpModeDraft(prefix)));
            } catch (err) {
                console.warn('[SP] gagal menyimpan draft pindah mode:', err);
            }
            window.location.href = mode === 'oracle' ? SP_ORACLE_URL : SP_AUTO_URL;
        }

        function restoreSpModeDraftToAdd() {
            let draft = null;
            try {
                const raw = sessionStorage.getItem(SP_MODE_DRAFT_KEY);
                if (!raw) return;
                draft = JSON.parse(raw);
                sessionStorage.removeItem(SP_MODE_DRAFT_KEY);
            } catch (err) {
                sessionStorage.removeItem(SP_MODE_DRAFT_KEY);
                return;
            }

            if (!draft || !draft.expiresAt || draft.expiresAt < Date.now()) return;
            const set = (id, value) => {
                const el = document.getElementById(id);
                if (el && value !== undefined && value !== null && value !== '') el.value = value;
            };

            set('tanggalSpInput', draft.tanggal_sp);
            set('nilaiSpInput', draft.nilai_sp);
            set('nilaiPrInput', draft.nilai_pr);
            set('addDeskripsi', draft.deskripsi);
            set('addSph', draft.sph);
            set('addTglSph', draft.tgl_sph);
            set('addPromisedDate', draft.promised_date);
            set('addRfq', draft.rfq);
            set('addNomorPemenang', draft.nomor_pemenang);
            set('addTanggalPemenang', draft.tanggal_pemenang);
            set('addAwalKontrak', draft.awal_kontrak);
            set('addAkhirKontrak', draft.akhir_kontrak);
            set('addBidangIpItu', draft.bidang_ip_itu);
            set('addPenandatanganSci', draft.penandatangan_sci);
            set('addJabatanSci', draft.jabatan_sci);

            if (draft.ppbj_id) {
                setPrMode('ppbj');
                $('#ppbjSelect').val(draft.ppbj_id).trigger('change');
            } else if (draft.nomor_pr) {
                setPrMode('manual');
                $('#nomorPrManual').val(draft.nomor_pr);
                $('#nomorPrFinal').val(draft.nomor_pr);
            }

            updateJampelPreview('add');
            updateSpModeGuard('add');
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'info',
                title: 'Draft dipulihkan setelah pindah mode',
                showConfirmButton: false,
                timer: 2600,
                timerProgressBar: true,
                background: isDarkModeActive() ? '#111827' : '#ffffff',
                color: isDarkModeActive() ? '#f9fafb' : '#111827'
            });
        }

        updateSpModeGuard = function (prefix) {
            const box = document.getElementById(prefix === 'edit' ? 'editModeGuardSp' : 'addModeGuardSp');
            if (!box) return true;

            const value = getSpModeGuardValue(prefix);
            box.className = 'hidden mt-2 text-xs rounded-xl px-3 py-2 border';
            box.style.cssText = '';
            box.innerHTML = '';

            if (!value) {
                updateOracleReadinessChecklist(prefix);
                return true;
            }

            if (ORACLE_MODE_SP && value <= 50000000) {
                setSpModeGuardBox(
                    box,
                    'danger',
                    'Nilai belum sesuai untuk Mode Oracle ERP',
                    'Mode Oracle dipakai untuk SP di atas Rp50.000.000. Jika nilai ini memang di bawah batas tersebut, pindahkan ke mode SP Otomatis agar penomoran tetap rapi.',
                    'Kembali ke SP Otomatis',
                    'auto',
                    prefix
                );
                updateOracleReadinessChecklist(prefix);
                return false;
            }

            if (!ORACLE_MODE_SP && value > 50000000 && isCalibrationSpDraft(prefix)) {
                setSpModeGuardBox(
                    box,
                    'success',
                    'Khusus kalibrasi boleh memakai SP biasa',
                    'Nilai di atas Rp50.000.000 terdeteksi sebagai pengadaan kalibrasi, sehingga boleh tetap memakai penomoran SP otomatis sesuai arahan user.'
                );
                updateOracleReadinessChecklist(prefix);
                return true;
            }

            if (!ORACLE_MODE_SP && value > 50000000) {
                setSpModeGuardBox(
                    box,
                    'warning',
                    'Nilai masuk kategori Oracle ERP',
                    'SP di atas Rp50.000.000 sebaiknya memakai nomor dari Oracle ERP. Khusus pengadaan kalibrasi boleh tetap memakai SP biasa. Klik tombol di bawah untuk pindah mode tanpa kehilangan draft yang sudah diisi.',
                    'Pindah ke Mode Oracle',
                    'oracle',
                    prefix
                );
                updateOracleReadinessChecklist(prefix);
                return false;
            }

            if (ORACLE_MODE_SP) {
                setSpModeGuardBox(
                    box,
                    'success',
                    'Nilai sesuai untuk Mode Oracle ERP',
                    'Nomor SP dapat diketik manual sesuai nomor yang diterbitkan dari Oracle. Data tetap masuk ke daftar Oracle dan tidak bercampur dengan SP Otomatis.'
                );
            }

            updateOracleReadinessChecklist(prefix);
            return true;
        };

        function getOracleReadiness(prefix) {
            const isEdit = prefix === 'edit';
            const formSelector = isEdit ? '#editFormSp' : '#addFormSp';
            const nomorSp = document.getElementById(isEdit ? 'editNomorSp' : 'nomorSpInput')?.value?.trim() || '';
            const nilaiSp = getSpModeGuardValue(prefix);
            const nomorPr = document.getElementById(isEdit ? 'editNomorPrFinal' : 'nomorPrFinal')?.value?.trim() || '';
            const vendor = isEdit ? $('#editVendorSp').val() : $('#vendorSelectSp').val();
            const pic = isEdit ? $('#editPicSp').val() : $('.pic-select-sp').val();
            const itemReady = Array.from(document.querySelectorAll(`${isEdit ? '#editRows' : '#addRows'} .rt-editor`))
                .some(editor => (editor.textContent || '').trim().length > 0);

            return [
                { label: 'Nomor SP Oracle sudah diisi manual', ok: nomorSp.length > 0 },
                { label: 'Nilai SP di atas Rp50.000.000', ok: nilaiSp > 50000000 },
                { label: 'Nomor PR/PPBJ sudah terhubung atau diisi', ok: nomorPr.length > 0 },
                { label: 'Vendor dan PIC sudah dipilih', ok: !!vendor && vendor !== '__tambah__' && !!pic },
                { label: 'Minimal 1 item barang/jasa sudah ditulis', ok: itemReady }
            ];
        }

        function updateOracleReadinessChecklist(prefix) {
            if (!ORACLE_MODE_SP) return;
            const box = document.getElementById(prefix === 'edit' ? 'editOracleChecklist' : 'addOracleChecklist');
            if (!box) return;

            const items = getOracleReadiness(prefix);
            const readyCount = items.filter(item => item.ok).length;
            const total = items.length;
            const allReady = readyCount === total;

            box.style.background = isDarkModeActive() ? '#111827' : '#fff7ed';
            box.style.borderColor = allReady ? '#34d399' : '#f59e0b';
            box.style.color = isDarkModeActive() ? '#ffffff' : '#111827';
            box.innerHTML = `
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="text-sm font-black" style="color:${isDarkModeActive() ? '#ffffff' : '#111827'}">Checklist Kesiapan Oracle</div>
                        <div class="mt-1 text-xs font-semibold" style="color:${isDarkModeActive() ? '#fde68a' : '#92400e'}">
                            ${readyCount}/${total} syarat siap. Checklist ini membantu mencegah nomor Oracle salah mode sebelum disimpan.
                        </div>
                    </div>
                    <span class="shrink-0 rounded-full px-3 py-1 text-[11px] font-black" style="background:${allReady ? '#10b981' : '#f59e0b'};color:${allReady ? '#ffffff' : '#111827'}">
                        ${allReady ? 'Siap simpan' : 'Perlu cek'}
                    </span>
                </div>
                <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-2">
                    ${items.map(item => `
                        <div class="flex items-center gap-2 rounded-xl border px-3 py-2 text-xs font-bold"
                            style="background:${item.ok ? (isDarkModeActive() ? '#064e3b' : '#ecfdf5') : (isDarkModeActive() ? '#1f2937' : '#ffffff')};border-color:${item.ok ? '#34d399' : '#f59e0b'};color:${item.ok ? (isDarkModeActive() ? '#d1fae5' : '#065f46') : (isDarkModeActive() ? '#fef3c7' : '#92400e')}">
                            <span class="inline-flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-black"
                                style="background:${item.ok ? '#10b981' : '#f59e0b'};color:${item.ok ? '#ffffff' : '#111827'}">${item.ok ? '✓' : '!'}</span>
                            <span>${item.label}</span>
                        </div>
                    `).join('')}
                </div>
            `;
        }

        function getSuggestionUrlSp(isEdit = false) {
            const url = new URL(SUGGEST_URL_SP, window.location.origin);
            const tanggal = document.getElementById(isEdit ? 'editTanggalSp' : 'tanggalSpInput')?.value;
            if (tanggal) url.searchParams.set('tanggal', tanggal);
            if (ORACLE_MODE_SP) url.searchParams.set('oracle_mode', '1');
            return url.toString();
        }

        async function applyLatestNumberSp(isEdit = false) {
            if (ORACLE_MODE_SP) return null;
            const input = document.getElementById(isEdit ? 'editNomorSp' : 'nomorSpInput');
            const status = document.getElementById(isEdit ? 'editNomorStatusSp' : 'nomorStatusSp');
            const form = document.getElementById(isEdit ? 'editFormSp' : 'addFormSp');
            const modal = document.getElementById(isEdit ? 'editModal' : 'addModal');
            if (!input || !form || !modal || modal.classList.contains('hidden')) return null;
            const number = input.value, action = form.action, url = getSuggestionUrlSp(isEdit);
            const record = isEdit ? document.getElementById('editIdSp')?.value : '';
            const generation = isEdit ? editModalLoadSerial : 0;
            const current = () => input.value === number && form.action === action && url === getSuggestionUrlSp(isEdit)
                && !modal.classList.contains('hidden') && (!isEdit || (generation === editModalLoadSerial && document.getElementById('editIdSp')?.value === record));
            try {
                const data = await readSpLookup(`latest-number:${isEdit ? 'edit' : 'add'}`, url);
                if (!current() || data?.manual === true || !Array.isArray(data?.suggestions) || data.suggestions.length > 5) return null;
                const latest = data.suggestions[0];
                if (typeof latest !== 'string' || !latest.trim() || latest.length > 60) return null;
                input.value = latest;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                if (status) status.textContent = 'Nomor terbaru dipilih. Periksa kembali sebelum menyimpan.';
                return latest;
            } catch {
                return null;
            }
        }

        async function loadSuggestionsSp() {
            const box = document.getElementById('suggBoxSp');
            if (!box) return;
            const requestId = ++spSuggestionSerial, url = getSuggestionUrlSp();
            if (ORACLE_MODE_SP) {
                cancelSpLookup('suggestions');
                box.innerHTML = '<span class="text-xs text-amber-700 dark:text-amber-300">Mode Oracle: nomor SP diketik manual dari ERP</span>';
                return;
            }
            box.textContent = 'Memuat saran nomor…';
            try {
                const data = await readSpLookup('suggestions', url);
                if (requestId !== spSuggestionSerial || url !== getSuggestionUrlSp()) return;
                if (!data || !Array.isArray(data.suggestions) || data.suggestions.length > 5
                    || !data.suggestions.every(value => typeof value === 'string' && value.length > 0 && value.length <= 255)
                    || (data.last != null && (typeof data.last !== 'string' || data.last.length > 255))) throw new Error('Saran nomor belum lengkap. Silakan coba lagi.');
                box.replaceChildren();
                const label = document.createElement('span');
                label.className = 'text-xs text-gray-400 dark:text-gray-500 mr-1';
                label.textContent = data.last ? `Terakhir: ${data.last} →` : 'Saran:';
                box.appendChild(label);
                data.suggestions.forEach(value => {
                    const button = document.createElement('button');
                    button.type = 'button'; button.className = 'suggest-pill'; button.textContent = `✨ ${value}`;
                    button.addEventListener('click', () => {
                        if (requestId !== spSuggestionSerial || url !== getSuggestionUrlSp()) return;
                        const input = document.getElementById('nomorSpInput');
                        input.value = value; input.dispatchEvent(new Event('input'));
                    });
                    box.appendChild(button);
                });
            } catch (error) {
                if (requestId === spSuggestionSerial && url === getSuggestionUrlSp()) {
                    box.textContent = error.name === 'AbortError' ? 'Saran nomor belum dimuat.' : error.message;
                    appendSpLookupRetry(box, loadSuggestionsSp);
                }
            }
        }

        function attachNomorCheck(inputId, statusId, getExcludeId, dateInputId = null) {
            const input = document.getElementById(inputId), status = document.getElementById(statusId);
            if (!input || !status || spLookupCleanups.has(inputId)) return;
            const key = `number:${inputId}`;
            let timer = null, requestSerial = 0;
            const dateValue = () => dateInputId ? document.getElementById(dateInputId)?.value || '' : '';
            const cancel = () => { requestSerial++; clearTimeout(timer); timer = null; cancelSpLookup(key); setStatus(input, status, null, ''); };
            spLookupCleanups.set(inputId, cancel);
            const runCheck = () => {
                cancel();
                const number = input.value.trim(), date = dateValue(), exclude = String(getExcludeId() ?? 0), requestId = requestSerial;
                if (!number) { setStatus(input, status, null, ''); return; }
                const current = () => requestId === requestSerial && input.value.trim() === number && dateValue() === date && String(getExcludeId() ?? 0) === exclude;
                setStatus(input, status, 'checking', 'Memeriksa...');
                timer = setTimeout(async () => {
                    timer = null;
                    if (!current()) return;
                    try {
                        const url = new URL(CHECK_URL_SP, window.location.origin);
                        url.searchParams.set('nomor', number); url.searchParams.set('exclude_id', exclude);
                        if (ORACLE_MODE_SP) url.searchParams.set('oracle_mode', '1');
                        if (date) url.searchParams.set('tanggal', date);
                        const data = await readSpLookup(key, url.toString());
                        if (!current()) return;
                        if (!data || !['ok', 'duplicate', 'empty'].includes(data.status)
                            || (data.normalized_nomor != null && (typeof data.normalized_nomor !== 'string' || data.normalized_nomor.length > 255))
                            || ['warning', 'message'].some(field => data[field] != null && (typeof data[field] !== 'string' || data[field].length > 2048))) throw new Error('Hasil pemeriksaan belum lengkap. Silakan coba lagi.');
                        if (data.normalized_nomor) input.value = data.normalized_nomor;
                        if (data.status === 'empty') setStatus(input, status, null, '');
                        else if (data.status === 'duplicate') setStatus(input, status, 'duplicate', data.message || 'Nomor SP sudah digunakan.');
                        else if (data.warning) setStatus(input, status, 'warn', data.warning);
                        else setStatus(input, status, 'ok', 'Tersedia ✓');
                    } catch (error) {
                        if (error.name !== 'AbortError' && current()) {
                            setStatus(input, status, 'warn', error.message);
                            appendSpLookupRetry(status, runCheck);
                        }
                    }
                }, 400);
            };
            input.addEventListener('input', runCheck);
            if (dateInputId) document.getElementById(dateInputId)?.addEventListener('change', runCheck);
        }

        // ═══════════════════════════════════════
        // OPEN EDIT MODAL
        // ═══════════════════════════════════════
        function openEditModal(
            id,
            nomor,
            tgl,
            nilaiSp,
            nomorPr,
            nilaiPr,
            vendor,
            deskripsi,
            pic,
            sph,
            tglSph,
            promisedDate,
            rfq,
            nomorPemenang,
            tanggalPemenang,
            awalKontrak,
            akhirKontrak,
            bidangIpItu,
            penandatanganSci,
            jabatanSci,
            linkedPpbjNumbers = [],
            existingAllocations = {},
            existingAllocationMode = 'automatic'
        ) {
            if (spInlineVendorOperation) return;
            cancelSpFormLookups();
            const editLoadId = ++editModalLoadSerial;
            document.getElementById('editFormSp').action = `/sp/${id}`;
            window.ProcurementDetails?.reset(document.getElementById('editFormSp'));
            document.getElementById('editIdSp').value = id;
            document.getElementById('editNomorSp').value = nomor;
            document.getElementById('editTanggalSp').value = tgl || '';
            document.getElementById('editNilaiSp').value = formatRupiahFromNumber(nilaiSp);
            document.getElementById('editSph').value = (sph === 'null' || !sph) ? '' : sph;
            document.getElementById('editTglSph').value = tglSph || '';
            document.getElementById('editPromisedDate').value = promisedDate || '';
            document.getElementById('editRfq').value = rfq || '';
            document.getElementById('editNomorPemenang').value = nomorPemenang || '';
            document.getElementById('editTanggalPemenang').value = tanggalPemenang || '';
            document.getElementById('editAwalKontrak').value = awalKontrak || '';
            document.getElementById('editAkhirKontrak').value = akhirKontrak || '';
            document.getElementById('editBidangIpItu').value = bidangIpItu || '';
            document.getElementById('editPenandatanganSci').value = penandatanganSci || '';
            document.getElementById('editJabatanSci').value = jabatanSci || '';
            updateJampelPreview('edit');
            updateSpModeGuard('edit');
            document.getElementById('editDeskripsiBadge').classList.add('hidden');
            document.getElementById('editDeskripsiBadge').innerHTML = '';
            document.getElementById('editNilaiPrBadge').classList.add('hidden');
            document.getElementById('editNilaiPrBadge').innerHTML = '';

            editIdx = 5000;
            document.getElementById('editRows').innerHTML = '<div class="text-center py-4 text-gray-400 text-xs animate-pulse">Membuka data...</div>';
            document.getElementById('editSubtotalDisplay').style.display = 'none';
            document.getElementById('editItemCount').textContent = '0 item';

            // ── Reset UI PPBJ tanpa clear field (pakai helper khusus) ──
            _resetEditPpbjUiOnly();

            // ── Isi field SETELAH reset UI, urutan ini penting ──
            document.getElementById('editDeskripsiSp').value = deskripsi;
            document.getElementById('editNilaiPr').value = formatRupiahFromNumber(nilaiPr);

            // Set PPBJ dropdown — hanya untuk tampilan, tidak timpa field
            const editPpbjNumbers = Array.isArray(linkedPpbjNumbers) && linkedPpbjNumbers.length
                ? linkedPpbjNumbers.filter(Boolean)
                : (nomorPr && nomorPr !== 'null' && nomorPr.trim() ? [nomorPr] : []);

            if (editPpbjNumbers.length) {
                nomorPr = editPpbjNumbers[0];
                // Toggle UI ke mode PPBJ (tanpa clear field)
                _switchEditPpbjUiOnly('ppbj');

                editPpbjNumbers.forEach(number => {
                    if (!Array.from(document.getElementById('editPpbjSelect').options).some(option => option.value === number)) {
                        $('#editPpbjSelect').append(new Option(number, number, true, true));
                    }
                });
                $('#editPpbjSelect').val(editPpbjNumbers).trigger({ type: 'change', _suppressCustom: true });
                updateEditPrFinalValue();
                // The async read starts after the dialog becomes visible.
                document.getElementById('editFormSp').dataset.spPpbjState = 'loading';
            } else {
                _switchEditPpbjUiOnly('ppbj');
                $('#editNomorPrFinal').val('');
                renderSpphVendorRecommendation('edit', [], null);
                setSpAllocationItems('edit', []);
                document.getElementById('editFormSp').dataset.spPpbjState = 'ready';
            }

            const $ep = $('#editPicSp');
            ensureSelectHasValue('#editVendorSp', vendor);
            $ep.val(pic).trigger('change');
            document.getElementById('editNomorSp').dispatchEvent(new Event('input'));
            openModal('editModal');
            loadEditItems(id, editLoadId);
            if (editPpbjNumbers.length) loadEditPpbj(id, editPpbjNumbers, existingAllocations, existingAllocationMode, editLoadId);
            setTimeout(() => updateOracleReadinessChecklist('edit'), 150);
        }

        // ── Helper: reset state PPBJ tanpa menyentuh field deskripsi/nilaiPr ──
        function _resetEditPpbjUiOnly() {
            $('#editPpbjSelect').val(null).trigger('change');
            $('#editNomorPrManual').val('');
            $('#editPpbjInfo').addClass('hidden');
            $('#editPpbjStatus').html('');
            $('#editNomorPrFinal').val('');
            $('#editVendorMismatchConfirmed').val('0');
            renderSpphVendorRecommendation('edit', [], null);
        }

        // ── Helper: toggle UI mode PPBJ/manual tanpa clear field ──
        function _switchEditPpbjUiOnly(mode) {
            currentEditPrMode = mode;
            if (mode === 'ppbj') {
                $('#editPpbjSelect').prop('disabled', false).trigger('change.select2');
                $('#editPpbjModeBox').removeClass('hidden');
                $('#editManualModeBox').addClass('hidden');
                $('#editBtnPpbjMode').addClass('active-mode');
                $('#editBtnManualMode').removeClass('active-mode');
            } else {
                $('#editPpbjSelect').prop('disabled', true).trigger('change.select2');
                $('#editPpbjModeBox').addClass('hidden');
                $('#editManualModeBox').removeClass('hidden');
                $('#editBtnPpbjMode').removeClass('active-mode');
                $('#editBtnManualMode').addClass('active-mode');
            }
        }

        // ═══════════════════════════════════════
        // VENDOR BARU INLINE
        // ═══════════════════════════════════════
        const VENDOR_STORE_URL = SP_PAGE_CONFIG.vendorStoreUrl;
        const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]').content;

        function cancelNewVendor() {
            if (spInlineVendorOperation) return;
            const $select = $('#vendorSelectSp');
            const previousVendor = String($select.data('vendorBeforeAdd') || '').trim();
            $select.val(previousVendor || null).trigger('change');
            $select.removeData('vendorBeforeAdd');
            document.getElementById('newVendorBoxSp').classList.add('hidden');
            resetNewVendorForm();
        }
        function resetNewVendorForm() { if (spInlineVendorOperation) return; ['newVendorNama', 'newVendorAlamat', 'newVendorTelp', 'newVendorFax', 'newVendorEmail', 'newVendorNpwp', 'newVendorDirektur', 'newVendorJabatan'].forEach(id => { const el = document.getElementById(id); if (el) { el.value = ''; el.removeAttribute('aria-invalid'); } }); setVendorStatus('', ''); updateVendorProfileChecklistSp(); }
        function setVendorStatus(msg, type) { const el = document.getElementById('newVendorStatus'); if (!msg) { el.classList.add('hidden'); return; } el.classList.remove('hidden', 'bg-red-100', 'text-red-700', 'bg-green-100', 'text-green-700', 'dark:bg-red-900/30', 'dark:text-red-400', 'dark:bg-green-900/30', 'dark:text-green-400'); if (type === 'error') el.classList.add('bg-red-100', 'dark:bg-red-900/30', 'text-red-700', 'dark:text-red-400'); else el.classList.add('bg-green-100', 'dark:bg-green-900/30', 'text-green-700', 'dark:text-green-400'); el.textContent = msg; }

        function updateVendorProfileChecklistSp() {
            const box = document.getElementById('newVendorChecklistSp');
            const target = box?.querySelector('[data-vendor-checklist-items]');
            if (!target) return;

            const filled = id => (document.getElementById(id)?.value || '').trim().length > 0;
            const checks = [
                ['Nama wajib', filled('newVendorNama')],
                ['Kontak', filled('newVendorTelp') || filled('newVendorEmail')],
                ['NPWP', filled('newVendorNpwp')],
                ['Penanggung jawab', filled('newVendorDirektur') && filled('newVendorJabatan')],
            ];

            target.innerHTML = checks.map(([label, ok]) =>
                `<span class="${ok ? 'text-emerald-700 dark:text-emerald-300 font-black' : 'text-slate-500 dark:text-slate-300'}">${ok ? '✓' : '○'} ${escapedHtml(label)}</span>`
            ).join('');
        }

        /* BEGIN SP INLINE VENDOR SAVE */
        let spInlineVendorOperation = null, spInlineVendorEpoch = 0;
        const spInlineVendorFields = {
            nama_vendor: ['newVendorNama', 255], alamat: ['newVendorAlamat', 500],
            telepon: ['newVendorTelp', 50], fax: ['newVendorFax', 50], email: ['newVendorEmail', 255],
            npwp: ['newVendorNpwp', 50], direktur: ['newVendorDirektur', 255], jabatan: ['newVendorJabatan', 255]
        };
        function inlineVendorValuesSp() {
            return Object.fromEntries(Object.entries(spInlineVendorFields).map(([name, [id]]) => [name, document.getElementById(id).value.trim()]));
        }
        function showInlineVendorListSp(name) {
            const url = new URL('/vendors', window.location.origin);
            url.searchParams.set('search', name);
            const link = document.createElement('a');
            link.href = url.href; link.target = '_blank'; link.rel = 'noopener';
            link.textContent = 'Periksa daftar vendor di tab baru'; link.className = 'block mt-2 font-semibold underline';
            document.getElementById('newVendorStatus').appendChild(link);
        }
        function releaseInlineVendorSp(operation) {
            if (spInlineVendorOperation !== operation) return;
            operation.controls.forEach(([node, disabled]) => { node.disabled = disabled; });
            delete operation.form.dataset.inlineVendorSaving;
            if (operation.busy === null) operation.box.removeAttribute('aria-busy'); else operation.box.setAttribute('aria-busy', operation.busy);
            document.getElementById('newVendorBtnText').textContent = operation.buttonText;
            document.getElementById('newVendorSpinner').classList.toggle('hidden', operation.spinnerHidden);
            spInlineVendorOperation = null;
        }
        async function inlineVendorRequestSp(url, body, controller) {
            let timer, onAbort;
            try {
                const cancelled = new Promise((resolve, reject) => {
                    onAbort = () => reject(new DOMException('Penyimpanan belum terkonfirmasi.', 'AbortError'));
                    controller.signal.addEventListener('abort', onAbort, { once: true });
                    if (controller.signal.aborted) onAbort();
                });
                timer = setTimeout(() => controller.abort(), 30000);
                return await Promise.race([cancelled, (async () => {
                    const response = await fetch(url, { method: 'POST', body, signal: controller.signal, cache: 'no-store', credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': CSRF_TOKEN } });
                    if (controller.signal.aborted) throw new DOMException('Dibatalkan', 'AbortError');
                    if (response.redirected || !response.headers.get('content-type')?.toLowerCase().includes('application/json')) throw new Error('Unconfirmed vendor response');
                    const data = await response.json();
                    if (controller.signal.aborted) throw new DOMException('Dibatalkan', 'AbortError');
                    if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('Incomplete vendor response');
                    if (!response.ok) throw Object.assign(new Error('Vendor request rejected'), { status: response.status, fields: response.status === 422 ? data.errors : null });
                    return data;
                })()]);
            } finally {
                clearTimeout(timer);
                if (onAbort) controller.signal.removeEventListener('abort', onAbort);
            }
        }
        async function saveNewVendor() {
            const form = document.getElementById('addFormSp'), box = document.getElementById('newVendorBoxSp');
            if (spInlineVendorOperation || form.dataset.procurementSaving === 'true' || box.classList.contains('hidden')) return;
            Object.values(spInlineVendorFields).forEach(([id]) => document.getElementById(id).removeAttribute('aria-invalid'));
            const values = inlineVendorValuesSp();
            let invalid;
            if (!values.nama_vendor) invalid = ['nama_vendor', 'Nama vendor wajib diisi.'];
            for (const [name, [, max]] of Object.entries(spInlineVendorFields)) {
                if (!invalid && Array.from(values[name]).length > max) invalid = [name, `Maksimal ${max} karakter untuk kolom ini.`];
            }
            if (!invalid && values.email) {
                const emailCheck = document.createElement('input'); emailCheck.type = 'email'; emailCheck.value = values.email;
                if (emailCheck.validity.typeMismatch) invalid = ['email', 'Masukkan alamat email lengkap, misalnya nama@perusahaan.co.id.'];
            }
            if (invalid) {
                const input = document.getElementById(spInlineVendorFields[invalid[0]][0]);
                input.setAttribute('aria-invalid', 'true'); input.focus(); setVendorStatus(invalid[1], 'error'); return;
            }
            let url;
            try { url = new URL(VENDOR_STORE_URL, window.location.origin); if (url.origin !== window.location.origin) throw new Error(); }
            catch { setVendorStatus('Alamat penyimpanan tidak valid. Muat ulang halaman sebelum mencoba lagi.', 'error'); return; }
            const body = new FormData();
            body.append('_token', CSRF_TOKEN); body.append('is_active', '1');
            Object.entries(values).forEach(([name, value]) => { if (value) body.append(name, value); });
            const operation = { form, box, epoch: spInlineVendorEpoch, action: form.action, controller: new AbortController(),
                controls: [...new Set([...box.querySelectorAll('input,textarea,button'), ...form.querySelectorAll('button[type="submit"],#vendorSelectSp,#toggleNewVendorSp'), ...document.getElementById('addModal').querySelectorAll('button[onclick*="closeModal"]')])].map(node => [node, node.disabled]),
                busy: box.getAttribute('aria-busy'), buttonText: document.getElementById('newVendorBtnText').textContent,
                spinnerHidden: document.getElementById('newVendorSpinner').classList.contains('hidden'), selection: $('#vendorSelectSp').val() };
            spInlineVendorOperation = operation; form.dataset.inlineVendorSaving = 'true'; box.setAttribute('aria-busy', 'true');
            operation.controls.forEach(([node]) => { node.disabled = true; });
            document.getElementById('newVendorBtnText').textContent = 'Menyimpan vendor…';
            document.getElementById('newVendorSpinner').classList.remove('hidden');
            setVendorStatus('Menunggu konfirmasi penyimpanan vendor…', '');
            let confirmed = false;
            try {
                const data = await inlineVendorRequestSp(url.href, body, operation.controller);
                if (spInlineVendorOperation !== operation || operation.epoch !== spInlineVendorEpoch) return;
                if (!Number.isSafeInteger(data.id) || data.id < 1 || typeof data.nama_vendor !== 'string' || data.nama_vendor !== values.nama_vendor) throw new Error('Mismatched vendor response');
                confirmed = true;
                if (form.action !== operation.action || document.getElementById('addModal').classList.contains('hidden')
                    || JSON.stringify(inlineVendorValuesSp()) !== JSON.stringify(values) || $('#vendorSelectSp').val() !== operation.selection) {
                    setVendorStatus('Vendor sudah disimpan. Isian terbaru tetap dipertahankan; pilih vendor melalui daftar.', '');
                    showInlineVendorListSp(values.nama_vendor); return;
                }
                ensureSelectHasValue('#vendorSelectSp', data.nama_vendor);
                $('#vendorSelectSp').removeData('vendorBeforeAdd');
                releaseInlineVendorSp(operation);
                box.classList.add('hidden'); resetNewVendorForm();
                Swal.fire({ toast: true, position: 'top-end', icon: 'success', titleText: 'Vendor berhasil ditambahkan', text: data.nama_vendor,
                    showConfirmButton: false, timer: 3000, timerProgressBar: true,
                    background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
            } catch (error) {
                if (spInlineVendorOperation !== operation || operation.epoch !== spInlineVendorEpoch) return;
                releaseInlineVendorSp(operation);
                const messages = { 401: 'Sesi berakhir. Masuk kembali sebelum menyimpan vendor.', 419: 'Sesi formulir berakhir. Periksa daftar vendor lalu muat ulang halaman.',
                    403: 'Anda tidak memiliki akses untuk menambah vendor.', 429: 'Terlalu banyak permintaan. Tunggu sebentar sebelum mencoba lagi.' };
                if (error.status === 422) {
                    let first;
                    for (const [name, [id]] of Object.entries(spInlineVendorFields)) {
                        const raw = error.fields?.[name], message = Array.isArray(raw) ? raw.find(value => typeof value === 'string' && value.length <= 1000) : null;
                        if (!message) continue;
                        const input = document.getElementById(id); input.setAttribute('aria-invalid', 'true');
                        first ||= { input, message };
                    }
                    setVendorStatus(first?.message || 'Periksa isian vendor sebelum mencoba lagi.', 'error'); first?.input.focus();
                } else if (messages[error.status]) setVendorStatus(messages[error.status], 'error');
                else {
                    setVendorStatus(confirmed ? 'Vendor sudah disimpan. Pilih vendor dari daftar untuk melanjutkan.' : 'Status penyimpanan belum dapat dipastikan. Isian tetap ada. Periksa daftar vendor sebelum menyimpan ulang.', 'error');
                    showInlineVendorListSp(values.nama_vendor);
                }
            } finally { releaseInlineVendorSp(operation); }
        }
        window.addEventListener('pagehide', () => {
            spInlineVendorEpoch++;
            const operation = spInlineVendorOperation;
            if (!operation) return;
            operation.controller.abort(); releaseInlineVendorSp(operation);
            setVendorStatus('Status penyimpanan belum terkonfirmasi. Periksa daftar vendor sebelum menyimpan ulang.', 'error');
            showInlineVendorListSp(document.getElementById('newVendorNama').value.trim());
        });
        /* END SP INLINE VENDOR SAVE */


        /* BEGIN SP MANUAL PR READS */
        function attachManualPrCheck(prefix) {
            const edit = prefix === 'edit';
            const input = document.getElementById(edit ? 'editNomorPrManual' : 'nomorPrManual');
            const status = document.getElementById(edit ? 'editPpbjStatus' : 'ppbjStatus');
            const badge = document.getElementById(edit ? 'editDeskripsiBadge' : 'addDeskripsiBadge');
            const key = `manual-pr:${prefix}`;
            if (!input || !status || spLookupCleanups.has(key)) return;
            let timer, serial = 0;
            const cancel = () => { serial++; clearTimeout(timer); cancelSpLookup(key); setStatus(input, status, null, ''); input.style.borderColor = ''; };
            spLookupCleanups.set(key, cancel);
            const run = () => {
                cancel();
                if (edit) updateEditPrFinalValue(); else updatePrFinalValue();
                const number = input.value.trim(), requestId = serial;
                const record = edit ? document.getElementById('editIdSp')?.value : '';
                const current = () => serial === requestId && input.value.trim() === number
                    && (edit ? currentEditPrMode : currentPrMode) === 'manual'
                    && (!edit || document.getElementById('editIdSp')?.value === record);
                if (!number || !current()) return;
                badge?.classList.add('hidden');
                setStatus(input, status, 'checking', 'Memeriksa PR manual…');
                timer = setTimeout(async () => {
                    if (!current()) return;
                    try {
                        const url = new URL(PPBJ_CHECK_URL, window.location.origin);
                        url.searchParams.set('ppbj_no', number);
                        const data = await readSpLookup(key, url.href);
                        if (!current()) return;
                        if (!data || !['available', 'already_linked', 'cancelled', 'manual'].includes(data.status)
                            || (data.message != null && (typeof data.message !== 'string' || data.message.length > 2048))) throw new Error('Hasil pemeriksaan PR belum lengkap. Silakan coba lagi.');
                        if (data.status === 'available') setStatus(input, status, 'duplicate', 'Nomor ini ada di database PPBJ. Gunakan mode Pilih PPBJ agar otomatis terhubung.');
                        else if (data.status === 'already_linked') setStatus(input, status, 'warn', data.message || 'PR sudah terhubung dengan SP. Gunakan mode Pilih PPBJ.');
                        else if (data.status === 'cancelled') setStatus(input, status, 'duplicate', data.message || 'PPBJ sudah dibatalkan.');
                        else setStatus(input, status, 'ok', 'Nomor manual belum terdaftar di PPBJ.');
                    } catch (error) {
                        if (error.name !== 'AbortError' && current()) {
                            setStatus(input, status, 'warn', error.message);
                            appendSpLookupRetry(status, run);
                        }
                    }
                }, 500);
            };
            input.addEventListener('input', run);
            input.addEventListener('blur', () => { if (!input.value.trim()) cancel(); });
        }
        /* END SP MANUAL PR READS */

        /* BEGIN SP EDIT READS */
        function ensureSpEditDataReady(form) {
            const states = [form.dataset.spItemsState, form.dataset.spPpbjState];
            if (!states.some(state => state === 'loading' || state === 'error')) return true;
            Swal.fire({ title: 'Data edit belum lengkap', text: 'Tunggu hingga rincian barang dan referensi PR selesai dimuat. Jika gagal, klik Cek ulang sebelum menyimpan.', icon: 'info' });
            return false;
        }

        async function loadEditPpbj(id, numbers, allocations, allocationMode, loadId) {
            const form = document.getElementById('editFormSp');
            const status = document.getElementById('editPpbjStatus');
            const selection = JSON.stringify(numbers);
            const current = () => loadId === editModalLoadSerial && String(document.getElementById('editIdSp').value) === String(id)
                && !document.getElementById('editModal').classList.contains('hidden') && currentEditPrMode === 'ppbj'
                && JSON.stringify($('#editPpbjSelect').val() || []) === selection;
            form.dataset.spPpbjState = 'loading';
            status.textContent = 'Memeriksa referensi PR tersimpan…';
            try {
                const url = new URL(PPBJ_CHECK_URL, window.location.origin);
                numbers.forEach(number => url.searchParams.append('ppbj_nos[]', number));
                const data = await readSpLookup('edit-ppbj', url.href);
                if (!current()) return;
                if (!data || !['available', 'already_linked', 'manual', 'cancelled'].includes(data.status)
                    || ![data.spph_vendors, data.package_items].every(value => value == null || Array.isArray(value))) throw new Error('Referensi PR belum lengkap. Silakan coba lagi.');
                if (data.status === 'cancelled') throw new Error('PPBJ tersimpan sudah dibatalkan. Periksa atau pilih referensi PR yang sesuai.');
                if (data.status === 'manual') {
                    _switchEditPpbjUiOnly('manual');
                    $('#editNomorPrManual').val(numbers[0]);
                    updateEditPrFinalValue();
                    renderSpphVendorRecommendation('edit', [], null);
                    setSpAllocationItems('edit', []);
                    status.textContent = 'Nomor PR tersimpan menggunakan mode manual.';
                } else {
                    status.textContent = 'Terhubung dengan PPBJ';
                    renderSpphVendorRecommendation('edit', data.spph_vendors || [], data.spph_nomor || null);
                    setSpAllocationItems('edit', data.package_items || [], allocations, allocationMode);
                }
                form.dataset.spPpbjState = 'ready';
            } catch (error) {
                if (!current()) return;
                form.dataset.spPpbjState = 'error';
                status.textContent = error.name === 'AbortError' ? 'Pemeriksaan PR tertunda. Silakan cek ulang.' : error.message;
                appendSpLookupRetry(status, () => loadEditPpbj(id, numbers, allocations, allocationMode, loadId));
            }
        }

        async function loadEditItems(spId, loadId = editModalLoadSerial) {
            const form = document.getElementById('editFormSp'), rows = document.getElementById('editRows');
            const current = () => loadId === editModalLoadSerial && String(document.getElementById('editIdSp')?.value || '') === String(spId)
                && !document.getElementById('editModal').classList.contains('hidden');
            if (!current()) return;
            form.dataset.spItemsState = 'loading';
            rows.textContent = 'Memuat rincian barang…';
            try {
                const data = await readSpLookup('edit-items', `/sp/${encodeURIComponent(spId)}/items`);
                if (!current()) return;
                if (!Array.isArray(data) || !data.every(item => item && typeof item === 'object' && !Array.isArray(item)
                    && typeof item.nama_barang === 'string'
                    && ['satuan', 'jumlah', 'harga_satuan', 'subtotal', 'tgl_pemenuhan'].every(field => item[field] == null || ['string', 'number'].includes(typeof item[field])))) throw new Error('Rincian barang belum lengkap. Silakan coba lagi.');
                rows.replaceChildren();
                form.dataset.spItemsState = 'ready';
                (data.length ? data : [null]).forEach(item => addRow('edit', item));
            } catch (error) {
                if (!current()) return;
                form.dataset.spItemsState = 'error';
                rows.textContent = error.name === 'AbortError' ? 'Pemuatan rincian tertunda. Silakan cek ulang.' : error.message;
                appendSpLookupRetry(rows, () => loadEditItems(spId, loadId));
            }
        }
        /* END SP EDIT READS */


        let obCurrentStep = 1, isFirstOpen = true, obFinished = false;
        function getCsrfToken() { const m = document.querySelector('meta[name="csrf-token"]'); return m ? m.content : ''; }

        function showOnboarding() {
            try {
                if (obFinished) return;
                const popup = document.getElementById('onboardingPopup');
                if (!popup) return;
                obCurrentStep = 1;
                updateObSteps();
                popup.style.display = 'flex';
                popup.classList.remove('closing');
                document.body.style.overflow = 'hidden';
                if (!isFirstOpen) {
                    fetch('/sp/onboarding-view?t=' + Date.now(), { method: 'POST', headers: { 'X-CSRF-TOKEN': getCsrfToken(), 'Content-Type': 'application/json' } })
                        .then(r => r.json()).then(data => { if (data.status === 'finished') { obFinished = true; } }).catch(() => { });
                }
                isFirstOpen = false;
            } catch (e) { console.error('[OB] Error:', e); }
        }

        function closeOnboarding() {
            try {
                const popup = document.getElementById('onboardingPopup');
                if (!popup) return;
                popup.classList.add('closing');
                setTimeout(() => {
                    popup.style.display = 'none';
                    popup.classList.remove('closing');
                    document.body.style.overflow = '';
                    if (obFinished) { hideFloatBtn(); } else { showFloatBtn(); }
                }, 400);
                fetch('/sp/onboarding-seen?t=' + Date.now(), { method: 'POST', headers: { 'X-CSRF-TOKEN': getCsrfToken(), 'Content-Type': 'application/json' } }).catch(() => { });
            } catch (e) { console.error('[OB] Error:', e); }
        }

        function finishOnboarding() {
            try {
                const card = document.querySelector('.onboarding-card');
                if (card) {
                    const confetti = document.createElement('div');
                    confetti.className = 'ob-confetti';
                    const colors = ['#0ea5e9', '#6366f1', '#8b5cf6', '#22c55e', '#f59e0b', '#ef4444'];
                    for (let i = 0; i < 30; i++) {
                        const p = document.createElement('div');
                        p.className = 'ob-confetti-piece';
                        p.style.left = Math.random() * 100 + '%';
                        p.style.background = colors[Math.floor(Math.random() * colors.length)];
                        p.style.animationDelay = Math.random() * 0.5 + 's';
                        p.style.animationDuration = (2 + Math.random() * 2) + 's';
                        p.style.borderRadius = Math.random() > 0.5 ? '50%' : '2px';
                        confetti.appendChild(p);
                    }
                    card.appendChild(confetti);
                }
                setTimeout(() => closeOnboarding(), 600);
            } catch (e) { closeOnboarding(); }
        }

        function nextObStep(s) { obCurrentStep = s; updateObSteps(); }
        function prevObStep(s) { obCurrentStep = s; updateObSteps(); }
        function updateObSteps() {
            document.querySelectorAll('.ob-step').forEach(el => { el.classList.remove('active'); if (parseInt(el.dataset.step) === obCurrentStep) el.classList.add('active'); });
            document.querySelectorAll('.ob-progress-dot').forEach(dot => { const n = parseInt(dot.dataset.dot); dot.classList.remove('active', 'done'); if (n < obCurrentStep) dot.classList.add('done'); if (n === obCurrentStep) dot.classList.add('active'); });
        }

        function showFloatBtn() { const b = document.getElementById('onboardingFloatBtn'); if (b && !obFinished) { b.style.display = 'flex'; b.style.visibility = 'visible'; } }
        function hideFloatBtn() { const b = document.getElementById('onboardingFloatBtn'); if (b) { b.style.display = 'none'; b.style.visibility = 'hidden'; } }

        async function checkOnboardingStatus() {
            try {
                const r = await fetch('/sp/onboarding-status?t=' + Date.now(), { headers: { 'X-CSRF-TOKEN': getCsrfToken() } });
                if (!r.ok) return;
                const data = await r.json();
                if (data.finished) { hideFloatBtn(); return; }
                if (!data.seen) { setTimeout(() => showOnboarding(), 1200); return; }
                if (data.seen && data.left > 0) { showFloatBtn(); return; }
                hideFloatBtn();
            } catch (e) { console.error('[OB] Error:', e); }
        }

        // ════════════════════════════════════════════════════════════
        // RICH TEXT EDITOR (SP)
        // ════════════════════════════════════════════════════════════
        const RT_FONTS = ['Arial', 'Times New Roman', 'Calibri', 'Courier New', 'Verdana', 'Tahoma'];
        const rtSavedSel = {};
        let sizeDebounce = {};

        function rtSaveSel(edId) {
            try {
                const sel = window.getSelection();
                if (sel.rangeCount > 0) {
                    const ed = document.getElementById(edId);
                    if (ed && ed.contains(sel.anchorNode))
                        rtSavedSel[edId] = sel.getRangeAt(0).cloneRange();
                }
            } catch (e) { }
        }

        function rtRestoreSel(edId) {
            try {
                const ed = document.getElementById(edId);
                if (!ed || !rtSavedSel[edId]) return false;
                const range = rtSavedSel[edId];
                if (!ed.contains(range.startContainer) || !ed.contains(range.endContainer)) {
                    delete rtSavedSel[edId];
                    return false;
                }
                ed.focus();
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
                return true;
            } catch (e) {
                return false;
            }
        }

        function buildRtToolbar(edId) {
            return `<div class="rt-toolbar" data-rt="${edId}">
                                                    <div class="rt-group">
                                                        <button type="button" class="rt-btn" data-cmd="bold" title="Tebal"><b>B</b></button>
                                                        <button type="button" class="rt-btn" data-cmd="italic" title="Miring"><i>I</i></button>
                                                        <button type="button" class="rt-btn" data-cmd="underline" title="Garis Bawah"><u>U</u></button>
                                                        <button type="button" class="rt-btn" data-cmd="strikeThrough" title="Coret"><s>S</s></button>
                                                    </div>
                                                    <div class="rt-sep"></div>
                                                    <div class="rt-group">
                                                        <button type="button" class="rt-btn" data-cmd="justifyLeft" title="Rata Kiri" style="font-size:10px">◁</button>
                                                        <button type="button" class="rt-btn" data-cmd="justifyCenter" title="Rata Tengah" style="font-size:10px">◧</button>
                                                        <button type="button" class="rt-btn" data-cmd="justifyRight" title="Rata Kanan" style="font-size:10px">▷</button>
                                                    </div>
                                                    <div class="rt-sep"></div>
                                                    <div class="rt-group">
                                                        <button type="button" class="rt-btn" data-cmd="insertUnorderedList" title="Bullet" style="font-size:11px">•≡</button>
                                                        <button type="button" class="rt-btn" data-cmd="insertOrderedList" title="Number" style="font-size:10px">1.</button>
                                                    </div>
                                                    <div class="rt-sep"></div>
                                                    <div class="rt-group">
                                                        <button type="button" class="rt-btn" data-cmd="undo" title="Undo" style="font-size:10px">↩</button>
                                                        <button type="button" class="rt-btn" data-cmd="redo" title="Redo" style="font-size:10px">↪</button>
                                                    </div>
                                                </div>`;
        }

        function initRt(editorId) {
            const ed = document.getElementById(editorId);
            const tb = document.querySelector(`[data-rt="${editorId}"]`);
            if (!ed || !tb) return;

            ed.addEventListener('mouseup', () => rtSaveSel(editorId));
            ed.addEventListener('keyup', () => rtSaveSel(editorId));

            tb.querySelectorAll('[data-cmd]').forEach(btn => {
                btn.addEventListener('mousedown', e => {
                    e.preventDefault();
                    try { document.execCommand(btn.dataset.cmd, false, null); } catch (e2) { }
                    syncHidden(editorId);
                    rtSaveSel(editorId);
                });
            });

            ['keyup', 'mouseup', 'click', 'input'].forEach(ev => {
                ed.addEventListener(ev, () => syncHidden(editorId));
            });

            ed.addEventListener('paste', e => {
                e.preventDefault();
                const html = (e.clipboardData || window.clipboardData).getData('text/html');
                if (html) {
                    document.execCommand('insertHTML', false, html.replace(/<\/?(meta|link|style|script)[^>]*>/gi, ''));
                } else {
                    document.execCommand('insertText', false, (e.clipboardData || window.clipboardData).getData('text/plain'));
                }
                syncHidden(editorId);
            });
        }

        function syncHidden(editorId) {
            const ed = document.getElementById(editorId);
            const hd = document.getElementById('hid-' + editorId);
            if (ed && hd) hd.value = ed.innerHTML;
        }

        function syncAll(formEl) {
            formEl.querySelectorAll('.rt-editor').forEach(ed => syncHidden(ed.id));
        }

        function setRt(editorId, html) {
            const ed = document.getElementById(editorId);
            if (ed) {
                ed.innerHTML = html || '';
                syncHidden(editorId);
            }
        }

        // ════════════════════════════════════════════════════════════
        // ITEMS MANAGEMENT (SP)
        // ════════════════════════════════════════════════════════════
        let addIdx = 0, editIdx = 5000;

        function buildSatOpts(s) {
            const options = (typeof SATUANS !== 'undefined' ? SATUANS : []).map(v =>
                `<option value="${escapedHtml(v)}"${v === s ? ' selected' : ''}>${escapedHtml(v)}</option>`
            ).join('');
            const legacy = s && !SATUANS.includes(s) && s !== ADD_SATUAN_VALUE ? `<option value="${escapedHtml(s)}" selected>${escapedHtml(s)}</option>` : '';
            return `${options}${legacy}<option value="${ADD_SATUAN_VALUE}">+ Tambah satuan baru...</option>`;
        }

        const quickAddSatuan = window.SatuanUI.createQuick({names: SATUANS, url: SATUAN_STORE_URL, csrfToken: SP_PAGE_CONFIG.csrfToken, sentinel: ADD_SATUAN_VALUE});

        function formatRupiahInput(v) {
            let n = String(v).replace(/\D/g, '');
            if (n === '') return '';
            n = n.replace(/^0+/, '') || '0';
            return n.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }

        function calculateRowSubtotal(mode, idx) {
            const prefix = mode === 'add' ? 'add' : 'edit';
            const jumlahInput = document.getElementById(`${prefix}-${idx}-jumlah`);
            const hargaInput = document.getElementById(`${prefix}-${idx}-harga`);
            const subtotalEl = document.getElementById(`${prefix}-${idx}-subtotal`);

            if (!jumlahInput || !hargaInput || !subtotalEl) return;

            const jumlah = parseFloat(jumlahInput.value.replace(/\./g, '')) || 0;
            const harga = parseFloat(hargaInput.value.replace(/\./g, '')) || 0;
            const subtotal = jumlah * harga;

            subtotalEl.textContent = subtotal > 0 ? 'Rp ' + formatRupiahInput(subtotal.toString()) : '-';
            subtotalEl.classList.remove('updated');
            void subtotalEl.offsetWidth;
            subtotalEl.classList.add('updated');

            updateGrandTotal(mode);
        }

        function getNilaiSpNumber(mode) {
            const inputId = mode === 'edit' ? 'editNilaiSp' : 'nilaiSpInput';
            return parseFloat(stripRupiah(document.getElementById(inputId)?.value || '0')) || 0;
        }

        function getSpItemTotalInfo(mode) {
            const prefix = mode === 'edit' ? 'edit' : 'add';
            const wrapper = document.getElementById(`${prefix}Rows`);
            let total = 0;
            let filledRows = 0;
            let rows = 0;

            wrapper?.querySelectorAll('.item-row').forEach(row => {
                rows++;
                const editorText = row.querySelector('.rt-editor')?.innerText?.trim() || '';
                const satuan = row.querySelector('select[name*="[satuan]"]')?.value?.trim() || '';
                const jumlah = row.querySelector('input[name*="[jumlah]"]')?.value?.trim() || '';
                const harga = row.querySelector('input[name*="[harga_satuan]"]')?.value?.trim() || '';
                const subtotalText = row.querySelector('.subtotal-value')?.textContent || '';
                const subtotal = parseFloat(subtotalText.replace(/[^\d]/g, '')) || 0;

                if (editorText || satuan || jumlah || harga || subtotal > 0) {
                    filledRows++;
                }
                total += subtotal;
            });

            return { rows, filledRows, total };
        }

        function syncSingleItemPriceFromNilaiSp(mode, force = false) {
            const prefix = mode === 'edit' ? 'edit' : 'add';
            const wrapper = document.getElementById(`${prefix}Rows`);
            const rows = wrapper ? Array.from(wrapper.querySelectorAll('.item-row')) : [];
            const nilaiSp = getNilaiSpNumber(mode);

            if (rows.length !== 1 || nilaiSp <= 0) return false;

            const row = rows[0];
            const idx = row.dataset.idx;
            const jumlahInput = document.getElementById(`${prefix}-${idx}-jumlah`);
            const hargaInput = document.getElementById(`${prefix}-${idx}-harga`);
            if (!jumlahInput || !hargaInput) return false;

            const qty = parseFloat(String(jumlahInput.value || '').replace(/\./g, '').replace(',', '.')) || 0;
            if (qty <= 0) return false;

            const canAutoSync = force || !hargaInput.value.trim() || row.dataset.autoSpPrice === '1';
            if (!canAutoSync) return false;

            const hargaSatuan = Math.round(nilaiSp / qty);
            hargaInput.value = formatRupiahInput(String(hargaSatuan));
            row.dataset.autoSpPrice = '1';
            calculateRowSubtotal(mode, idx);
            return true;
        }

        function handleItemQuantityInput(mode, idx) {
            const synced = syncSingleItemPriceFromNilaiSp(mode);
            if (!synced) calculateRowSubtotal(mode, idx);
        }

        function validateSpItemsTotalBeforeSubmit(prefix, form, event) {
            if (form.dataset.itemTotalConfirmed === '1') return false;

            const info = getSpItemTotalInfo(prefix);
            const nilaiSp = getNilaiSpNumber(prefix);
            if (info.filledRows <= 0 || nilaiSp <= 0 || info.total <= 0) return false;
            if (Math.abs(info.total - nilaiSp) <= 1) return false;

            event.preventDefault();
            const selisih = Math.abs(info.total - nilaiSp);
            const itemText = info.filledRows > 1 ? `${info.filledRows} baris barang` : '1 baris barang';

            Swal.fire({
                icon: 'warning',
                title: 'Total barang beda dari Nilai SP',
                html: `
                    <div class="text-left text-sm leading-relaxed space-y-3">
                        <p>Daftar barang sudah diisi (${itemText}), tetapi totalnya belum sama dengan nilai final SP.</p>
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-900 dark:border-amber-600 dark:bg-amber-900/30 dark:text-amber-100">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <div><div class="text-[10px] font-black uppercase opacity-70">Nilai SP</div><div class="font-black">Rp ${formatRupiahInput(String(nilaiSp))}</div></div>
                                <div><div class="text-[10px] font-black uppercase opacity-70">Total barang</div><div class="font-black">Rp ${formatRupiahInput(String(info.total))}</div></div>
                                <div><div class="text-[10px] font-black uppercase opacity-70">Selisih</div><div class="font-black">Rp ${formatRupiahInput(String(selisih))}</div></div>
                            </div>
                        </div>
                        <p class="text-slate-600 dark:text-slate-300">Saran sistem: samakan total daftar barang dengan Nilai SP agar cetakan dan audit tidak membingungkan.</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Tetap simpan',
                cancelButtonText: 'Perbaiki dulu',
                confirmButtonColor: '#f59e0b',
                cancelButtonColor: '#2563eb',
                background: document.documentElement.classList.contains('dark') ? '#0f172a' : '#fff',
                color: document.documentElement.classList.contains('dark') ? '#f8fafc' : '#111827'
            }).then(result => {
                if (result.isConfirmed) {
                    form.dataset.itemTotalConfirmed = '1';
                    form.requestSubmit();
                }
            });

            return true;
        }

        function updateGrandTotal(mode) {
            const prefix = mode === 'add' ? 'add' : 'edit';
            const wrapper = document.getElementById(`${prefix}Rows`);
            const displayEl = document.getElementById(`${prefix}SubtotalDisplay`);
            const valueEl = document.getElementById(`${prefix}SubtotalValue`);
            const countEl = document.getElementById(`${prefix}ItemCount`);

            if (!wrapper || !displayEl || !valueEl) return;

            let grandTotal = 0;
            let itemCount = 0;

            wrapper.querySelectorAll('.item-row').forEach(row => {
                const subtotalText = row.querySelector('.subtotal-value');
                if (subtotalText) {
                    const val = subtotalText.textContent.replace(/[^\d]/g, '');
                    grandTotal += parseFloat(val) || 0;
                }
                itemCount++;
            });

            if (itemCount > 0) {
                displayEl.style.display = 'flex';
                valueEl.textContent = 'Rp ' + formatRupiahInput(grandTotal.toString());
                // ── FIX BUG 8: Animasikan container (.subtotal-display), bukan hanya value ──
                displayEl.classList.remove('updated');
                void displayEl.offsetWidth;
                displayEl.classList.add('updated');
            } else {
                displayEl.style.display = 'none';
            }

            if (countEl) countEl.textContent = `${itemCount} item${itemCount !== 1 ? 's' : ''}`;
            scheduleSpModeGuard(mode);
        }

        function addRow(mode, item = null, shouldScroll = false) {
            const wrapper = document.getElementById(mode === 'add' ? 'addRows' : 'editRows');
            if (mode === 'edit' && ['loading', 'error'].includes(document.getElementById('editFormSp')?.dataset.spItemsState)) return;
            const idx = mode === 'add' ? addIdx++ : editIdx++;
            const prefix = mode === 'add' ? 'add' : 'edit';
            const rowNum = wrapper.querySelectorAll('.item-row').length + 1;
            const edId = `rt-${prefix}-${idx}`;

            const jumlah = item?.jumlah || '';
            // ── FIX BUG 5: Format harga dari database ──
            const harga = item?.harga_satuan
                ? formatRupiahInput(String(Math.round(parseFloat(String(item.harga_satuan).replace(/\./g, '').replace(',', '.')))))
                : '';
            const subtotal = item?.subtotal
                ? parseFloat(String(item.subtotal).replace(/\./g, '').replace(',', '.'))
                : 0;

            const rowHtml = `
                                            <div class="item-row" data-idx="${idx}" data-mode="${mode}">
                                                <span class="row-badge">${rowNum}</span>
                                                <button type="button" class="btn-rm" onclick="removeRowSp(this)" title="Hapus baris">×</button>

                                                <div class="mt-1">
                                                    <span class="item-label">Nama Barang / Jasa</span>
                                                    ${buildRtToolbar(edId)}
                                                    <div class="rt-editor" contenteditable="true" id="${edId}"
                                                         data-ph="Ketik nama barang / jasa..."
                                                         onfocus="rtSaveSel('${edId}')"
                                                         oninput="updateOracleReadinessChecklist('${mode}'); scheduleSpModeGuard('${mode}')"></div>
                                                    <input type="hidden" name="items[${idx}][nama_barang]" id="hid-${edId}">
                                                </div>

                                                <div class="item-grid-sp mt-2">
                                                    <div>
                                                        <span class="item-label">Satuan</span>
                                                        <select name="items[${idx}][satuan]" class="m-select">
                                                            <option value="">— Pilih —</option>
                                                            ${buildSatOpts(item?.satuan || '')}
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <span class="item-label">Qty</span>
                                                        <input type="text" name="items[${idx}][jumlah]" id="${prefix}-${idx}-jumlah"
                                                               value="${jumlah}" placeholder="1"
                                                               class="m-input" style="text-align:center"
                                                               oninput="handleItemQuantityInput('${mode}', ${idx})">
                                                    </div>
                                                    <div>
                                                        <span class="item-label">Harga Satuan</span>
                                                        <input type="text" name="items[${idx}][harga_satuan]" id="${prefix}-${idx}-harga"
                                                               value="${harga}" placeholder="0"
                                                               class="m-input harga-input"
                                                               oninput="this.closest('.item-row').dataset.autoSpPrice='0';this.value=formatRupiahInput(this.value);calculateRowSubtotal('${mode}', ${idx})">
                                                    </div>
                                                    <div>
                                                        <span class="item-label">Subtotal</span>
                                                        <div id="${prefix}-${idx}-subtotal" class="subtotal-value"
                                                             style="font-size:.78rem; padding:5px 7px; background:#f0fdf4; border-radius:6px; border:1px solid #bbf7d0;">
                                                            ${subtotal > 0 ? 'Rp ' + formatRupiahInput(subtotal.toString()) : '-'}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>`;

            wrapper.insertAdjacentHTML('beforeend', rowHtml);
            initRt(edId);

            if (item?.nama_barang) {
                setRt(edId, item.nama_barang);
            }

            updateGrandTotal(mode);

            const newRow = wrapper.lastElementChild;
            if (newRow && shouldScroll) {
                newRow.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }

        function removeRowSp(btn) {
            const row = btn.closest('.item-row');
            const wrapper = row.closest('#addRows, #editRows');
            const mode = row.dataset.mode || 'add';

            if (wrapper.querySelectorAll('.item-row').length <= 1) {
                Swal.fire({ toast: true, position: 'top-end', icon: 'warning', title: 'Minimal 1 baris!', showConfirmButton: false, timer: 2000 });
                return;
            }

            const editor = row.querySelector('.rt-editor');
            if (editor) {
                const edId = editor.id;
                delete rtSavedSel[edId];
                if (sizeDebounce[edId]) { clearTimeout(sizeDebounce[edId]); delete sizeDebounce[edId]; }
            }

            row.classList.add('removing');
            setTimeout(() => { row.remove(); renumber(wrapper); updateGrandTotal(mode); }, 350);
        }

        function renumber(w) {
            w.querySelectorAll('.item-row .row-badge').forEach((b, i) => {
                b.textContent = i + 1;
                b.style.transform = 'scale(1.2)';
                setTimeout(() => { b.style.transform = 'scale(1)'; }, 150);
                b.style.transition = 'transform .15s';
            });
        }

        // ── FIX BUG 9: Tambahkan parameter err pada catch ──
        function initVendorAjaxSelectSp(selector, placeholder) {
            const $select = $(selector);
            $select.select2({
                placeholder,
                allowClear: true,
                width: '100%',
                minimumInputLength: 0,
                ajax: {
                    url: VENDOR_SEARCH_URL,
                    dataType: 'json',
                    delay: 250,
                    data: params => ({ q: params.term || '' }),
                    processResults: data => ({
                        results: (Array.isArray(data) ? data : (data.results || [])).map(vendor => {
                            const name = vendor.nama_vendor || vendor.text || vendor.id || '';
                            return {
                                id: name,
                                text: name,
                                alamat: vendor.alamat || '',
                                telepon: vendor.telepon || '',
                                email: vendor.email || '',
                                jabatan: vendor.jabatan || ''
                            };
                        })
                    }),
                    cache: true
                },
                templateResult: item => {
                    if (item.loading) return 'Mencari vendor...';
                    const $row = $('<div class="py-1">')
                        .append($('<div class="font-semibold text-gray-900 dark:text-gray-100">').text(item.text || '-'));
                    const meta = [item.jabatan, item.telepon, item.email].filter(Boolean).join(' • ');
                    if (meta) $row.append($('<div class="text-[11px] text-gray-500 dark:text-gray-400">').text(meta));
                    return $row;
                },
                templateSelection: item => item.text || item.id || ''
            });
        }

        const spModeGuardTimers = {};
        function scheduleSpModeGuard(prefix, delay = 120) {
            clearTimeout(spModeGuardTimers[prefix]);
            spModeGuardTimers[prefix] = setTimeout(() => updateSpModeGuard(prefix), delay);
        }

        $(document).ready(function () {
            attachManualPrCheck('add');
            attachManualPrCheck('edit');
            const cfg = ph => ({ placeholder: ph, allowClear: true, width: '100%' });
            initVendorAjaxSelectSp('#vendorSelectSp', '-- Pilih Vendor --');
            $('.pic-select-sp').select2(cfg('-- Pilih PIC --'));
            initVendorAjaxSelectSp('#editVendorSp', '-- Pilih Vendor --');
            $('.edit-pic-sp').select2(cfg('-- Pilih PIC --'));

            // Init PPBJ Select2
            initPpbjSelect2('.sp-ppbj-select', 'ppbjInfo', 'ppbjStatus', 'ppbjInfoContent', () => updatePrFinalValue(), 'addDeskripsi', 'addDeskripsiBadge');
            initPpbjSelect2('.edit-sp-ppbj-select', 'editPpbjInfo', 'editPpbjStatus', 'editPpbjInfoContent', () => updateEditPrFinalValue(), 'editDeskripsiSp', 'editDeskripsiBadge');

            // Init rupiah
            initRupiahInput('nilaiSpInput');
            initRupiahInput('nilaiPrInput');
            initRupiahInput('editNilaiSp');
            initRupiahInput('editNilaiPr');

            $('#nilaiSpInput').on('input paste', () => setTimeout(() => {
                syncSingleItemPriceFromNilaiSp('add'); updateJampelPreview('add'); scheduleSpModeGuard('add', 80);
                spAllocationState.add.mode === 'automatic' ? autoAllocateSp('add') : updateSpAllocationTotals('add');
            }, 0));
            $('#editNilaiSp').on('input paste', () => setTimeout(() => {
                syncSingleItemPriceFromNilaiSp('edit'); updateJampelPreview('edit'); scheduleSpModeGuard('edit', 80);
                spAllocationState.edit.mode === 'automatic' ? autoAllocateSp('edit') : updateSpAllocationTotals('edit');
            }, 0));
            $('#addFormSp').on('input change', 'input, select, textarea', function () {
                if (this.form) this.form.dataset.itemTotalConfirmed = '0';
                setTimeout(() => {
                    updateOracleReadinessChecklist('add');
                    scheduleSpModeGuard('add');
                }, 0);
            });
            $('#editFormSp').on('input change', 'input, select, textarea', function () {
                if (this.form) this.form.dataset.itemTotalConfirmed = '0';
                setTimeout(() => {
                    updateOracleReadinessChecklist('edit');
                    scheduleSpModeGuard('edit');
                }, 0);
            });
            $(document).on('focus', 'select[name$="[satuan]"]', function () {
                this.dataset.previousValue = this.value || '';
            });
            $(document).on('change', 'select[name$="[satuan]"]', function () {
                if (this.value === ADD_SATUAN_VALUE) {
                    quickAddSatuan(this);
                } else {
                    this.dataset.previousValue = this.value || '';
                }
            });
            $('#toggleNewVendorSp').on('click', function () {
                if (spInlineVendorOperation) return;
                const box = document.getElementById('newVendorBoxSp');
                if (!box) return;
                box.classList.toggle('hidden');
                if (!box.classList.contains('hidden')) {
                    updateVendorProfileChecklistSp();
                    setTimeout(() => document.getElementById('newVendorNama')?.focus(), 50);
                }
            });
            $('#newVendorBoxSp').on('input', 'input, textarea', updateVendorProfileChecklistSp);
            $('#vendorSelectSp, .pic-select-sp, #editVendorSp, #editPicSp, #ppbjSelect, #editPpbjSelect')
                .on('change select2:select select2:clear', () => {
                    setTimeout(() => {
                        updateOracleReadinessChecklist('add');
                        updateOracleReadinessChecklist('edit');
                        scheduleSpModeGuard('add');
                        scheduleSpModeGuard('edit');
                    }, 0);
                });

            // Vendor toggle
            $('#vendorSelectSp').on('select2:selecting', function (event) {
                if (event.params?.args?.data?.id === '__tambah__') {
                    $(this).data('vendorBeforeAdd', $(this).val() || '');
                }
            });
            $('#vendorSelectSp').on('change', function () {
                if ($(this).val() === '__tambah__') { document.getElementById('newVendorBoxSp').classList.remove('hidden'); document.getElementById('newVendorNama').focus(); }
                else {
                    document.getElementById('newVendorBoxSp').classList.add('hidden');
                    $(this).removeData('vendorBeforeAdd');
                    resetNewVendorForm();
                }
                updateSpphVendorRecommendation('add');
            });
            $('#editVendorSp').on('change', function () {
                updateSpphVendorRecommendation('edit');
            });
            $(document).on('click', '[data-spph-vendor]', function () {
                selectRecommendedSpphVendor($(this).data('spph-prefix'), $(this).data('spph-vendor'));
            });

            // Nomor check
            attachNomorCheck('nomorSpInput', 'nomorStatusSp', () => 0, 'tanggalSpInput');
            attachNomorCheck('editNomorSp', 'editNomorStatusSp', () => document.getElementById('editIdSp').value || 0, 'editTanggalSp');
            document.getElementById('tanggalSpInput')?.addEventListener('change', loadSuggestionsSp);

            function swalThemeSp() {
                const dark = document.documentElement.classList.contains('dark');
                return {
                    background: dark ? '#0f172a' : '#ffffff',
                    color: dark ? '#f8fafc' : '#111827',
                    confirmButtonColor: '#2563eb'
                };
            }

            function ajaxErrorMessageSp(data) {
                if (data?.errors) {
                    const first = Object.values(data.errors).flat().find(Boolean);
                    if (first) return first;
                }
                return data?.message || 'Data belum bisa disimpan. Silakan cek kembali isian form.';
            }

            async function submitFormAjaxSp(form, isEdit = false) {
                if (form.dataset.inlineVendorSaving === 'true') return;
                if (isEdit && (form.dataset.spItemsState || form.dataset.spPpbjState) && !ensureSpEditDataReady(form)) return;
                if (form.dataset.procurementSaving === 'true') return;
                form.dataset.procurementSaving = 'true';
                const submitBtn = form.querySelector('button[type="submit"]');
                const originalHtml = submitBtn ? submitBtn.innerHTML : '';
                const previousInert = form.inert;
                let saved = false, writeStarted = false, saveTimer;
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.innerHTML = 'Menyiapkan simulasi...';
                }

                try {
                    if (window.ProcurementDetails && !await window.ProcurementDetails.beforeSave(form)) return;
                    if (!await window.ProcurementReview.confirm(form, 'sp', isEdit)) return;
                    if (submitBtn) submitBtn.innerHTML = 'Menyimpan...';
                    form.inert = true;
                    const body = new FormData(form);
                    const controller = new AbortController();
                    saveTimer = setTimeout(() => controller.abort(), 90000);
                    writeStarted = true;
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body,
                        signal: controller.signal,
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });

                    const contentType = response.headers.get('content-type') || '';
                    if (!contentType.includes('application/json') || response.redirected) throw new Error('Unconfirmed save response');
                    const data = await response.json();
                    clearTimeout(saveTimer);
                    saveTimer = undefined;

                    if (response.ok) {
                        if (typeof data?.message !== 'string' || typeof data?.redirect !== 'string') throw new Error('Incomplete save response');
                        saved = true;
                        if (submitBtn) submitBtn.innerHTML = 'Tersimpan';
                        await Swal.fire({
                            title: 'Berhasil disimpan',
                            text: data?.message || 'Data SP berhasil disimpan.',
                            icon: 'success',
                            timer: 900,
                            showConfirmButton: false,
                            ...swalThemeSp()
                        }).then(() => {
                            window.location.href = data?.redirect || window.location.href;
                        });
                        return;
                    }

                    const message = ajaxErrorMessageSp(data);
                    if (data?.conflict || response.status === 409) {
                        const canRenumber = data?.conflict_type === 'sp_number' && data?.renumber_allowed === true && !window.SP_PAGE_CONFIG?.oracleMode;
                        const result = await Swal.fire({
                            title: 'Nomor bentrok / data berubah',
                            html: `<div class="text-left leading-relaxed">${escapedHtml(message)}<br><br>${canRenumber ? 'Ambil nomor berikutnya sesuai tanggal dokumen, lalu periksa dan simpan ulang.' : 'Periksa referensi dan isian yang disebutkan di atas. Isian form tetap dipertahankan.'}</div>`,
                            icon: 'warning',
                            showCancelButton: canRenumber,
                            confirmButtonText: canRenumber ? 'Ambil Nomor Terbaru' : 'Periksa Isian',
                            cancelButtonText: 'Tetap di Form',
                            ...swalThemeSp()
                        });

                        if (canRenumber && result.isConfirmed) {
                            const latest = await applyLatestNumberSp(isEdit);
                            Swal.fire({
                                title: latest ? 'Nomor terbaru siap dipakai' : 'Saran nomor belum bisa dimuat',
                                text: latest ? `Nomor diganti ke ${latest}. Silakan cek lalu simpan ulang.` : 'Saran belum diterapkan. Isian tetap dipertahankan. Periksa tanggal, nomor, dan koneksi sebelum mencoba lagi.',
                                icon: latest ? 'success' : 'info',
                                ...swalThemeSp()
                            });
                        }
                        return;
                    }

                    Swal.fire({
                        title: 'Simpan gagal',
                        text: message,
                        icon: 'error',
                        ...swalThemeSp()
                    });
                } catch (error) {
                    await Swal.fire({
                        title: saved ? 'Data sudah disimpan' : writeStarted ? 'Periksa status penyimpanan' : 'Persiapan simpan belum selesai',
                        text: saved ? 'Data sudah tersimpan. Buka daftar SP untuk melihat hasilnya.' : writeStarted ? 'Status penyimpanan belum dapat dipastikan. Isian tetap ada. Periksa daftar SP di tab lain sebelum menyimpan ulang agar tidak membuat data ganda.' : 'Isian form tetap ada. Periksa kembali sebelum mencoba menyimpan.',
                        footer: `<a href="${window.SP_PAGE_CONFIG?.oracleMode ? '/sp?oracle=1' : '/sp'}" target="_blank" rel="noopener">Periksa daftar SP di tab baru ↗</a>`,
                        icon: 'error',
                        ...swalThemeSp()
                    });
                } finally {
                    if (saveTimer !== undefined) clearTimeout(saveTimer);
                    if (!saved) {
                        form.inert = previousInert;
                        delete form.dataset.procurementSaving;
                        if (submitBtn) {
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = originalHtml;
                        }
                    }
                }
            }

            // ── FIX BUG 4 & Guard submit TAMBAH ──
            document.getElementById('addFormSp').addEventListener('submit', function (e) {
                if (this.dataset.inlineVendorSaving === 'true') { e.preventDefault(); return; }
                const $nomorStatus = $('#nomorStatusSp');
                if ($nomorStatus.html().includes('❌')) {
                    e.preventDefault();
                    Swal.fire({ title: 'Nomor Duplikat!', text: 'Nomor SP sudah digunakan.', icon: 'error', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                    return;
                }
                updatePrFinalValue();
                if (confirmVendorMismatchBeforeSubmit('add', this, e)) {
                    return;
                }
                if (!updateSpModeGuard('add')) {
                    e.preventDefault();
                    Swal.fire({
                        title: 'Mode penomoran tidak sesuai',
                        text: ORACLE_MODE_SP ? 'Nilai SP harus di atas Rp50.000.000 karena Anda berada di mode Oracle ERP.' : 'Nilai SP di atas Rp50.000.000 harus dibuat melalui mode Oracle ERP. Khusus kalibrasi boleh tetap memakai SP biasa.',
                        icon: 'warning',
                        background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff',
                        color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827'
                    });
                    return;
                }
                if (validateSpItemsTotalBeforeSubmit('add', this, e)) {
                    return;
                }
                if (!validateSpAllocationBeforeSubmit('add')) {
                    e.preventDefault();
                    return;
                }
                document.getElementById('nilaiSpInput').value = stripRupiah(document.getElementById('nilaiSpInput').value);
                document.getElementById('nilaiPrInput').value = stripRupiah(document.getElementById('nilaiPrInput').value);

                // ── FIX BUG 4: Strip titik dari semua harga_satuan item sebelum submit ──
                this.querySelectorAll('input[name*="[harga_satuan]"]').forEach(inp => {
                    inp.value = stripRupiah(inp.value);
                });

                syncAll(this);

                const $ppbjStatusEl = $('#ppbjStatus');
                if (currentPrMode === 'manual') {
                    const mv = $('#nomorPrManual').val().trim();
                    if (mv && ($ppbjStatusEl.html().includes('ada di database PPBJ') || $ppbjStatusEl.html().includes('sudah terhubung'))) {
                        e.preventDefault();
                        Swal.fire({ title: '⚠️ Nomor PR Tidak Valid untuk Manual!', html: `Gunakan mode <strong>"📋 Pilih PPBJ"</strong> agar otomatis terhubung.`, icon: 'warning', confirmButtonColor: '#0ea5e9', confirmButtonText: 'Mengerti', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                        return;
                    }
                }
                if ($ppbjStatusEl.html().includes('❌')) {
                    e.preventDefault();
                    Swal.fire({ title: 'PPBJ Tidak Valid!', icon: 'warning', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                    return;
                }
                e.preventDefault();
                submitFormAjaxSp(this, false);
            });

            // ── FIX BUG 3 & 4 & Guard submit EDIT ──
            document.getElementById('editFormSp').addEventListener('submit', function (e) {
                if (!ensureSpEditDataReady(this)) { e.preventDefault(); return; }
                // ── FIX BUG 3: Cek nomor SP duplikat di form edit ──
                if ($('#editNomorStatusSp').html().includes('❌')) {
                    e.preventDefault();
                    Swal.fire({ title: 'Nomor Duplikat!', text: 'Nomor SP sudah digunakan.', icon: 'error', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                    return;
                }

                updateEditPrFinalValue();
                if (confirmVendorMismatchBeforeSubmit('edit', this, e)) {
                    return;
                }
                if (!updateSpModeGuard('edit')) {
                    e.preventDefault();
                    Swal.fire({
                        title: 'Mode penomoran tidak sesuai',
                        text: ORACLE_MODE_SP ? 'Nilai SP harus di atas Rp50.000.000 karena Anda berada di mode Oracle ERP.' : 'Nilai SP di atas Rp50.000.000 harus dibuat melalui mode Oracle ERP. Khusus kalibrasi boleh tetap memakai SP biasa.',
                        icon: 'warning',
                        background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff',
                        color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827'
                    });
                    return;
                }
                if (validateSpItemsTotalBeforeSubmit('edit', this, e)) {
                    return;
                }
                if (!validateSpAllocationBeforeSubmit('edit')) {
                    e.preventDefault();
                    return;
                }
                document.getElementById('editNilaiSp').value = stripRupiah(document.getElementById('editNilaiSp').value);
                document.getElementById('editNilaiPr').value = stripRupiah(document.getElementById('editNilaiPr').value);

                // ── FIX BUG 4: Strip titik dari semua harga_satuan item sebelum submit ──
                this.querySelectorAll('input[name*="[harga_satuan]"]').forEach(inp => {
                    inp.value = stripRupiah(inp.value);
                });

                syncAll(this);

                const $editPpbjStatusEl = $('#editPpbjStatus');
                if (currentEditPrMode === 'manual') {
                    const mv = $('#editNomorPrManual').val().trim();
                    if (mv && ($editPpbjStatusEl.html().includes('ada di database PPBJ') || $editPpbjStatusEl.html().includes('sudah terhubung'))) {
                        e.preventDefault();
                        Swal.fire({ title: '⚠️ Nomor PR Tidak Valid untuk Manual!', html: `Gunakan mode <strong>"📋 Pilih PPBJ"</strong> agar otomatis terhubung.`, icon: 'warning', confirmButtonColor: '#0ea5e9', confirmButtonText: 'Mengerti', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                        return;
                    }
                }
                if ($editPpbjStatusEl.html().includes('❌')) {
                    e.preventDefault();
                    Swal.fire({ title: 'PPBJ Tidak Valid!', icon: 'warning', background: document.documentElement.classList.contains('dark') ? '#1f2937' : '#fff', color: document.documentElement.classList.contains('dark') ? '#f3f4f6' : '#111827' });
                    return;
                }
                e.preventDefault();
                submitFormAjaxSp(this, true);
            });

            // Search
            window.ProcurementFilters.bind({ apply: doSearch, lockedSearch: () => secureDeleteSearchSnapshot });

            initializeSpBackground();
            if ('requestIdleCallback' in window) {
                requestIdleCallback(checkOnboardingStatus, { timeout: 6000 });
            } else {
                setTimeout(checkOnboardingStatus, 5000);
            }
        });
