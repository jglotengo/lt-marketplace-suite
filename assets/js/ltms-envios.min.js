(function($) {
    'use strict';

    const nonce   = '';
    const ajaxUrl = '';
    let deleteTarget = null;
    let modalPreviousFocus = null;

    // ── Security helpers (EV-BUG-2 / EV-BUG-3) ───────────────────────────

    // EV-BUG-2: Escape Aveonline API data before inserting into HTML to
    // prevent stored XSS via recipient search. Escapes &, <, >, ", ' — safe
    // for both text content AND attribute values.
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = (text === null || text === undefined) ? '' : String(text);
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    // EV-BUG-3: Block javascript:, data:, vbscript: URLs from being injected
    // into href attributes. Only http(s) is allowed; anything else becomes '#'.
    function safeUrl(url) {
        if (!url) return '#';
        if (/^https?:\/\//i.test(url)) return url;
        return '#';
    }

    // ── Helpers ──────────────────────────────────────────────────────────
    function showMsg(el, html, type) {
        const colors = {
            success: { bg: '#f0fdf4', border: '#bbf7d0', color: '#166534' },
            error:   { bg: '#fef2f2', border: '#fecaca', color: '#991b1b' },
            info:    { bg: '#eff6ff', border: '#bfdbfe', color: '#1d4ed8' },
        };
        const c = colors[type] || colors.info;
        $(el).html(`<div style="padding:12px 16px;background:${c.bg};border:1px solid ${c.border};border-radius:8px;color:${c.color};font-size:0.85rem;">${html}</div>`).show();
    }

    function formatDate(dt) {
        if (!dt) return '—';
        return dt.replace('T', ' ').substring(0, 16);
    }

    // ── Cargar mis relaciones ─────────────────────────────────────────────
    function loadRelations() {
        $('#ltms-envios-tbody').html('<tr><td colspan="5" style="padding:32px;text-align:center;color:#9ca3af;">Cargando…</td></tr>');
        $.post(ajaxUrl, { action: 'ltms_vendor_list_relations', nonce }, function(res) {
            if (!res.success || !res.data.relations.length) {
                $('#ltms-envios-tbody').html('<tr><td colspan="5" style="padding:32px;text-align:center;color:#9ca3af;">Sin relaciones registradas.</td></tr>');
                return;
            }
            let rows = '';
            res.data.relations.forEach(r => {
                // FIX-P1-BATCH-A: escape every Aveonline-provided field before
                // injecting into HTML — both text content and attributes
                // (data-relacion, guias badges) — to prevent stored XSS if the
                // API returns HTML/JS in any field. Mirrors the escapeHtml()
                // already applied to the recipient-search results.
                const guias = (r.guias || '').split(',').map(g => g.trim()).filter(Boolean);
                const guiasBadge = guias.slice(0, 2).map(g =>
                    `<span style="display:inline-block;padding:2px 6px;background:#e0f2fe;color:#0369a1;border-radius:4px;font-size:0.72rem;font-family:monospace;margin:1px;">${escapeHtml(g)}</span>`
                ).join('') + (guias.length > 2 ? `<span style="font-size:0.72rem;color:#9ca3af;"> +${guias.length - 2}</span>` : '');
                const relEsc    = escapeHtml(r.relacionenvio);
                const transpEsc = escapeHtml(r.transportadora || '—');
                const fechaEsc  = escapeHtml(formatDate(r.fecha_aveonline || r.created_at));

                rows += `<tr style="border-bottom:1px solid #f3f4f6;">
                    <td style="padding:10px 16px;font-family:monospace;font-size:0.78rem;color:#4b5563;">${relEsc}</td>
                    <td style="padding:10px 16px;color:#374151;">${transpEsc}</td>
                    <td style="padding:10px 16px;">${guiasBadge}</td>
                    <td style="padding:10px 16px;color:#6b7280;white-space:nowrap;">${fechaEsc}</td>
                    <td style="padding:10px 16px;text-align:center;">
                        <div style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap;">
                            ${r.rutaimpresion ? `<a href="${safeUrl(r.rutaimpresion)}" target="_blank" rel="noopener noreferrer" style="padding:4px 10px;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;border-radius:5px;font-size:0.75rem;text-decoration:none;white-space:nowrap;">🖨 Imprimir</a>` : ''}
                            <button type="button" class="ltms-envios-delete-btn" data-relacion="${relEsc}"
                                    style="padding:4px 10px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:5px;font-size:0.75rem;cursor:pointer;white-space:nowrap;">
                                🗑 Eliminar
                            </button>
                        </div>
                    </td>
                </tr>`;
            });
            $('#ltms-envios-tbody').html(rows);
        });
    }

    // ── Crear relación ────────────────────────────────────────────────────
    $('#ltms-envios-create-btn').on('click', function() {
        const carrier = $('#ltms-envios-carrier').val();
        const guias   = $('#ltms-envios-guias').val().trim();
        const $res    = $('#ltms-envios-create-result');

        if (!carrier || !guias) {
            showMsg($res, 'Selecciona una transportadora e ingresa al menos un número de guía.', 'error');
            return;
        }

        $(this).prop('disabled', true).text('Creando…');
        $res.hide();

        $.post(ajaxUrl, { action: 'ltms_vendor_create_relation', nonce, transportadora: carrier, guias }, function(res) {
            $('#ltms-envios-create-btn').prop('disabled', false).text('✅ Crear relación de envío');
            if (!res.success) {
                // v2.9.99 REG-4 FIX: escape server message before HTML injection.
                var errMsg = (res.data && res.data.message) ? res.data.message : 'Error desconocido.';
                showMsg($res, '❌ ' + escapeHtml(errMsg), 'error');
                return;
            }
            const d = res.data;
            // FIX-P1-BATCH-A: escape Aveonline-controlled fields before
            // interpolating into the success toast HTML.
            const relEsc   = escapeHtml(d.relacionenvio);
            const fechaEsc = escapeHtml(d.fecha);
            const printBtn = d.rutaimpresion
                ? `<a href="${safeUrl(d.rutaimpresion)}" target="_blank" rel="noopener noreferrer" style="display:inline-block;margin-top:10px;padding:7px 14px;background:#1d4ed8;color:#fff;border-radius:6px;text-decoration:none;font-size:0.82rem;">🖨 Imprimir manifiesto</a>`
                : '';
            showMsg($res, `✅ Relación creada: <strong style="font-family:monospace;">${relEsc}</strong><br><span style="font-size:0.8rem;color:#6b7280;">${fechaEsc}</span>${printBtn}`, 'success');
            $('#ltms-envios-guias').val('');
            loadRelations();
        });
    });

    // ── Buscar destinatarios (autocomplete) ──────────────────────────────
    let searchTimer;
    $('#ltms-envios-recipient-search').on('input', function() {
        clearTimeout(searchTimer);
        const val = $(this).val().trim();
        if (val.length < 3) { $('#ltms-envios-recipient-results').hide(); return; }
        searchTimer = setTimeout(() => searchRecipients(val), 400);
    });

    $('#ltms-envios-recipient-btn').on('click', function() {
        const val = $('#ltms-envios-recipient-search').val().trim();
        if (val.length >= 3) searchRecipients(val);
    });

    function searchRecipients(param) {
        $('#ltms-envios-recipient-results').html('<span style="font-size:0.78rem;color:#6b7280;">Buscando…</span>').show();
        $.get(ajaxUrl, { action: 'ltms_aveonline_search_recipients', nonce, param }, function(res) {
            const $r = $('#ltms-envios-recipient-results');
            if (!res.success || !res.data.destinatarios.length) {
                $r.html('<span style="font-size:0.78rem;color:#9ca3af;">Sin resultados.</span>').show();
                return;
            }
            let html = '<div style="display:flex;flex-direction:column;gap:4px;max-height:180px;overflow-y:auto;">';
            res.data.destinatarios.forEach(d => {
                // EV-BUG-2: escape all Aveonline-provided fields before inserting
                // into HTML (both attributes and text content) to prevent stored XSS.
                // role="button" + tabindex="0" make each result keyboard-accessible
                // (WCAG 2.1 — see Enter/Space handler below).
                html += `<div class="ltms-recipient-item" role="button" tabindex="0" style="padding:8px 10px;background:#fff;border:1px solid #e0f2fe;border-radius:6px;cursor:pointer;font-size:0.8rem;" data-nombre="${escapeHtml(d.nombre)}" data-direccion="${escapeHtml(d.direccion)}" data-telefono="${escapeHtml(d.telefono || '')}">
                    <strong>${escapeHtml(d.nombre)}</strong> — ${escapeHtml(d.direccion)} <span style="color:#9ca3af;font-size:0.72rem;">${escapeHtml(d.telefono || '')}</span>
                </div>`;
            });
            html += '</div>';
            $r.html(html).show();
        });
    }

    // Al seleccionar un destinatario, poner su nombre en el campo de guías como referencia
    $(document).on('click', '.ltms-recipient-item', function() {
        const nombre = $(this).data('nombre');
        // Insertar referencia del destinatario en las notas del formulario (informativo)
        $('#ltms-envios-recipient-search').val(nombre);
        $('#ltms-envios-recipient-results').hide();
    });

    // EV-BUG-4 (WCAG 2.1): keyboard support for recipient items — Enter or Space
    // activates the item the same as a click.
    $(document).on('keydown', '.ltms-recipient-item', function(e) {
        if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
            e.preventDefault();
            $(this).trigger('click');
        }
    });

    // ── Eliminar relación ─────────────────────────────────────────────────
    // EV-BUG-4 (WCAG 2.1): modal management with focus restoration + Escape
    // to close + basic Tab focus trap. openDeleteModal() saves the currently
    // focused element so we can return focus to it on close.
    function openDeleteModal(relacion) {
        deleteTarget = relacion;
        $('#ltms-envios-delete-msg').text(`¿Eliminar la relación ${relacion} en Aveonline? Esta acción no se puede deshacer.`);
        modalPreviousFocus = document.activeElement;
        $('#ltms-envios-delete-modal').css('display', 'flex');
        // Move focus into the modal so screen readers announce it and keyboard
        // users can immediately Tab through the dialog actions.
        setTimeout(function() { $('#ltms-envios-delete-cancel').trigger('focus'); }, 0);
        $(document).on('keydown.ltms-modal', handleModalKeydown);
    }

    function closeDeleteModal() {
        $('#ltms-envios-delete-modal').hide();
        $(document).off('keydown.ltms-modal', handleModalKeydown);
        deleteTarget = null;
        if (modalPreviousFocus && typeof modalPreviousFocus.focus === 'function') {
            modalPreviousFocus.focus();
            modalPreviousFocus = null;
        }
    }

    function handleModalKeydown(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            closeDeleteModal();
            return;
        }
        if (e.key === 'Tab') {
            // Focus trap: keep Tab within the modal's focusable elements.
            const $focusable = $('#ltms-envios-delete-modal').find('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])')
                .filter(':visible:not(:disabled)');
            if (!$focusable.length) return;
            const first = $focusable.first()[0];
            const last  = $focusable.last()[0];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    }

    $(document).on('click', '.ltms-envios-delete-btn', function() {
        openDeleteModal($(this).data('relacion'));
    });

    $('#ltms-envios-delete-cancel').on('click', function() {
        closeDeleteModal();
    });

    $('#ltms-envios-delete-confirm').on('click', function() {
        if (!deleteTarget) return;
        $(this).prop('disabled', true).text('Eliminando…');

        $.post(ajaxUrl, { action: 'ltms_vendor_delete_relation', nonce, numero_relacion: deleteTarget }, function(res) {
            $('#ltms-envios-delete-confirm').prop('disabled', false).text('Eliminar');
            closeDeleteModal();
            if (res.success) {
                loadRelations();
            } else {
                LTMS.UX.toastError('Error', res.data?.message || 'Error al eliminar.');
            }
        });
    });

    $('#ltms-envios-refresh-btn').on('click', loadRelations);

    // ── Init ──────────────────────────────────────────────────────────────
    loadRelations();


    // ─── VSHIP: Mis Envíos (tracking + devoluciones) ──────────────────────

    function escVship(s) {
        if (!s) return '';
        var $d = $('<div/>'); $d.text(String(s)); return $d.html();
    }

    function loadVendorShipments() {
        var $tbody = $('#ltms-vship-tbody');
        var $loading = $('#ltms-vship-loading');
        var $table = $('#ltms-vship-table');
        var $empty = $('#ltms-vship-empty');
        if (!$tbody.length) return;

        $loading.show(); $table.hide(); $empty.hide();

        $.post(ajaxUrl, { action: 'ltms_vendor_shipments', nonce: nonce }, function(res) {
            $loading.hide();
            if (!res.success || !res.data.shipments || !res.data.shipments.length) {
                $empty.show();
                return;
            }
            $table.show();
            var rows = '';
            res.data.shipments.forEach(function(s) {
                var statusColor = '#6b7280';
                var statusLower = (s.shipping_status || '').toLowerCase();
                if (statusLower.indexOf('entreg') !== -1 || statusLower === 'delivered') statusColor = '#16a34a';
                else if (statusLower.indexOf('novedad') !== -1 || statusLower.indexOf('transit') !== -1) statusColor = '#f59e0b';
                else if (statusLower.indexOf('devuel') !== -1 || statusLower.indexOf('cancel') !== -1) statusColor = '#dc2626';
                else if (s.order_status === 'processing') statusColor = '#2563eb';

                var novedadHtml = s.novedad ? '<br><small style="color:#dc2626;">⚠ ' + escVship(s.novedad) + '</small>' : '';
                var carrierBadge = '<span style="background:#e8f4fd;color:#1a5276;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;">' + escVship(s.carrier) + '</span>' + (s.transportadora && s.transportadora.toLowerCase() !== s.carrier.toLowerCase() ? '<br><small style="color:#6b7280;font-size:10px;">' + escVship(s.transportadora) + '</small>' : '');
                var trackHtml = '<code style="font-size:12px;">' + escVship(s.tracking) + '</code>';
                var costHtml = s.shipping_cost > 0 ? '$' + Number(s.shipping_cost).toLocaleString('es-CO') : '—';
                var returnHtml = '';
                if (s.return_reason) {
                    returnHtml = '<span style="color:#d97706;font-size:12px;">↩ ' + escVship(s.return_reason) + '</span>';
                } else {
                    returnHtml = '<button type="button" class="ltms-vship-return-btn" data-order-id="' + s.order_id + '" style="padding:3px 10px;font-size:11px;border:1px solid #ddd;border-radius:4px;background:#fff;cursor:pointer;color:#d63638;">↩ Devolución</button>';
                }

                rows += '<tr>'
                    + '<td><a href="post.php?post=' + s.order_id + '&action=edit" style="font-weight:600;color:#1a5276;">#' + s.order_id + '</a></td>'
                    + '<td>' + escVship(s.date) + '</td>'
                    + '<td>' + escVship(s.customer_name) + '<br><small style="color:#6b7280;">' + escVship(s.dest_city) + '</small></td>'
                    + '<td>' + carrierBadge + '</td>'
                    + '<td>' + trackHtml + '</td>'
                    + '<td><span style="color:' + statusColor + ';font-weight:600;">' + escVship(s.shipping_status) + '</span>' + novedadHtml + '</td>'
                    + '<td>' + costHtml + '</td>'
                    + '<td>' + returnHtml + '</td>'
                    + '</tr>';
            });
            $tbody.html(rows);
        }).fail(function() {
            $loading.hide();
            $empty.text('Error cargando envíos.').show();
        });
    }

    var returnReasons = [
        { value: 'remorse', label: 'Me arrepentí / no lo quiero' },
        { value: 'wrong_product', label: 'El producto es distinto a lo publicado' },
        { value: 'defective', label: 'El producto llegó defectuoso o incompleto' },
        { value: 'carrier_damage', label: 'El producto llegó dañado por el transporte' }
    ];

    var payerHints = {
        platform: '🏛️ Plataforma absorbe el costo — no te cuesta nada.',
        vendor: '👤 Tu wallet asume el costo del retorno.',
        carrier: '🚚 El carrier asume (se abre disputa).'
    };

    $(document).on('click', '.ltms-vship-return-btn', function() {
        var orderId = $(this).data('order-id');
        $('#ltms-vship-return-order-id').val(orderId);
        var $sel = $('#ltms-vship-return-reason');
        $sel.html('<option value="">— Selecciona —</option>');
        returnReasons.forEach(function(r) { $sel.append('<option value="' + r.value + '">' + r.label + '</option>'); });
        $('#ltms-vship-return-payer-hint').hide();
        $('#ltms-vship-return-msg').hide();
        $('#ltms-vship-return-modal').css('display', 'flex');
    });

    $('#ltms-vship-return-reason').on('change', function() {
        var reason = $(this).val();
        var $hint = $('#ltms-vship-return-payer-hint');
        if (!reason) { $hint.hide(); return; }
        var payer = { remorse: 'platform', wrong_product: 'vendor', defective: 'vendor', carrier_damage: 'carrier' }[reason] || 'vendor';
        $hint.text(payerHints[payer] || '').show();
    });

    $('#ltms-vship-return-cancel').on('click', function() {
        $('#ltms-vship-return-modal').hide();
    });

    $('#ltms-vship-return-submit').on('click', function() {
        var orderId = $('#ltms-vship-return-order-id').val();
        var reason = $('#ltms-vship-return-reason').val();
        var motivo = $('#ltms-vship-return-motivo').val();
        var $btn = $(this);
        var $msg = $('#ltms-vship-return-msg');

        if (!reason) { alert('Selecciona el motivo.'); return; }

        $btn.prop('disabled', true).text('Procesando...');
        $.post(ajaxUrl, {
            action: 'ltms_vendor_request_return',
            nonce: nonce,
            order_id: orderId,
            reason: reason,
            motivo: motivo
        }, function(r) {
            $btn.prop('disabled', false).text('Procesar devolución');
            $msg.removeClass().addClass(r.success ? 'ltms-rp-msg-ok' : 'ltms-rp-msg-err')
                .text(r.data.message || 'Procesado.').show().css({ background: r.success ? '#d4edda' : '#f8d7da', color: r.success ? '#155724' : '#721c24', border: '1px solid ' + (r.success ? '#c3e6cb' : '#f5c6cb') });
            if (r.success) setTimeout(function() { $('#ltms-vship-return-modal').hide(); loadVendorShipments(); }, 2000);
        }).fail(function() {
            $btn.prop('disabled', false);
            $msg.text('Error de conexión.').show().css({ background: '#f8d7da', color: '#721c24' });
        });
    });

    $(document).on('click', '.ltms-nav-item[data-view="envios"], .ltms-bottom-nav-item[data-view="envios"]', function() {
        setTimeout(loadVendorShipments, 200);
    });
    setTimeout(loadVendorShipments, 500);

})(jQuery);
