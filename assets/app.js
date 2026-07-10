(function () {
  'use strict';

  function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // เดา prefix ที่เป็นไปได้จากชื่อตารางจริง เช่น shop1_orders, shop1_users -> "shop1_" (พบ 2 ตาราง)
  function detectPrefixes(tables) {
    var counts = {};
    tables.forEach(function (t) {
      var parts = t.split('_');
      var prefix = '';
      for (var i = 0; i < parts.length - 1; i++) {
        prefix += parts[i] + '_';
        if (prefix.length >= 2) {
          counts[prefix] = (counts[prefix] || 0) + 1;
        }
      }
    });
    return Object.keys(counts)
      .filter(function (p) { return counts[p] >= 2; })
      .map(function (p) { return { prefix: p, count: counts[p] }; })
      .sort(function (a, b) { return b.count - a.count || b.prefix.length - a.prefix.length; });
  }

  // เมื่อเลือกฐานข้อมูลแล้ว แสดงรายชื่อตารางจริงและ dropdown เดา prefix ให้เลือก เพื่อช่วยกำหนด prefix ให้ถูกต้อง
  function setupPrefixHelper(dbSelectId, prefixInputId, suggestSelectId, hintId) {
    var dbSelect = document.getElementById(dbSelectId);
    var prefixInput = document.getElementById(prefixInputId);
    var suggestSelect = document.getElementById(suggestSelectId);
    var hint = document.getElementById(hintId);
    if (!dbSelect || !prefixInput || !suggestSelect || !hint) return;

    dbSelect.addEventListener('change', function () {
      var db = dbSelect.value;
      suggestSelect.innerHTML = '<option value="">กำลังโหลด...</option>';
      hint.textContent = '';
      if (!db) {
        suggestSelect.innerHTML = '<option value="">-- เลือก db ก่อนเพื่อดู prefix ที่พบ --</option>';
        return;
      }
      fetch('ajax_tables.php?db=' + encodeURIComponent(db))
        .then(function (res) { return res.json(); })
        .then(function (tables) {
          if (!Array.isArray(tables)) {
            suggestSelect.innerHTML = '<option value="">เกิดข้อผิดพลาด</option>';
            return;
          }
          var candidates = detectPrefixes(tables);
          var opts = '<option value="">-- ไม่มี prefix / กำหนดเอง --</option>';
          candidates.slice(0, 8).forEach(function (c) {
            opts += '<option value="' + escapeHtml(c.prefix) + '">' + escapeHtml(c.prefix) + ' (' + c.count + ' ตาราง)</option>';
          });
          suggestSelect.innerHTML = opts;

          hint.innerHTML = tables.length
            ? '<strong>ตารางทั้งหมด (' + tables.length + '):</strong> ' + tables.map(escapeHtml).join(', ')
            : '<em>ไม่มีตารางในฐานข้อมูลนี้</em>';
        })
        .catch(function () {
          suggestSelect.innerHTML = '<option value="">โหลดรายชื่อตารางไม่สำเร็จ</option>';
        });
    });

    suggestSelect.addEventListener('change', function () {
      if (suggestSelect.value !== '') {
        prefixInput.value = suggestSelect.value;
      }
    });
  }

  setupPrefixHelper('source_db', 'source_prefix', 'source_prefix_suggest', 'source_table_hint');
  setupPrefixHelper('target_db', 'target_prefix', 'target_prefix_suggest', 'target_table_hint');

  function populateTableSelect(dbSelectId, tableSelectId) {
    var dbSelect = document.getElementById(dbSelectId);
    var tableSelect = document.getElementById(tableSelectId);
    if (!dbSelect || !tableSelect) return;

    dbSelect.addEventListener('change', function () {
      var db = dbSelect.value;
      tableSelect.innerHTML = '<option value="">กำลังโหลด...</option>';
      if (!db) {
        tableSelect.innerHTML = '<option value="">-- เลือกฐานข้อมูลก่อน --</option>';
        return;
      }
      fetch('ajax_tables.php?db=' + encodeURIComponent(db))
        .then(function (res) { return res.json(); })
        .then(function (tables) {
          if (!Array.isArray(tables)) {
            tableSelect.innerHTML = '<option value="">เกิดข้อผิดพลาด</option>';
            return;
          }
          var html = '<option value="">-- เลือกตาราง --</option>';
          tables.forEach(function (t) {
            html += '<option value="' + t.replace(/"/g, '&quot;') + '">' + t + '</option>';
          });
          tableSelect.innerHTML = html;
        })
        .catch(function () {
          tableSelect.innerHTML = '<option value="">โหลดรายชื่อตารางไม่สำเร็จ</option>';
        });
    });
  }

  populateTableSelect('source_db', 'source_table');
  populateTableSelect('target_db', 'target_table');

  // ==== Modal แสดง SQL เต็ม ๆ ให้อ่านง่าย (แทนกล่อง <details> เดิมที่เล็กเกินไป) ====
  (function setupSqlModal() {
    var modal = document.getElementById('sql-modal');
    if (!modal) return;
    var titleEl = document.getElementById('sql-modal-title');
    var bodyEl = document.getElementById('sql-modal-body');
    var warnEl = document.getElementById('sql-modal-warning');
    var closeBtn = document.getElementById('sql-modal-close');

    document.addEventListener('click', function (e) {
      var btn = e.target.closest('.view-sql-btn');
      if (!btn) return;
      var row = btn.closest('.diff-row');
      if (!row) return;

      var statements = [];
      try { statements = JSON.parse(row.dataset.statements); } catch (err) { statements = []; }

      titleEl.textContent = row.dataset.itemName || 'SQL';

      var riskyNote = row.dataset.riskyNote;
      if (riskyNote) {
        warnEl.textContent = '⚠ ' + riskyNote;
        warnEl.hidden = false;
      } else {
        warnEl.hidden = true;
      }

      bodyEl.innerHTML = '';
      statements.forEach(function (sql, i) {
        var step = document.createElement('div');
        step.className = 'sql-modal-step';
        if (statements.length > 1) {
          var label = document.createElement('div');
          label.className = 'sql-modal-step-label';
          label.textContent = 'ขั้นตอนที่ ' + (i + 1) + ' จาก ' + statements.length;
          step.appendChild(label);
        }
        var pre = document.createElement('pre');
        pre.textContent = sql;
        step.appendChild(pre);
        bodyEl.appendChild(step);
      });

      modal.showModal();
    });

    closeBtn.addEventListener('click', function () { modal.close(); });

    // คลิกที่ backdrop (นอกกล่องเนื้อหา) ให้ปิด modal
    modal.addEventListener('click', function (e) {
      if (e.target === modal) modal.close();
    });
  })();

  // ==== เปรียบเทียบโครงสร้าง: เลือกเป็นชุดแล้ว apply ผ่าน AJAX ทีละ section (ตาราง) ====
  (function setupBatchApply() {
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    if (!csrfMeta) return;
    var csrfToken = csrfMeta.getAttribute('content');

    // checkbox "เลือกทั้งหมด" ของแต่ละ grid ย่อย (thead) เลือกเฉพาะแถวใน <table> นั้น
    document.querySelectorAll('.select-all-in-grid').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var table = cb.closest('table');
        if (!table) return;
        table.querySelectorAll('.row-select').forEach(function (rowCb) {
          rowCb.checked = cb.checked;
        });
      });
    });

    // checkbox "เลือกทั้งหมด" ระดับ section (ทั้งตารางที่เปรียบเทียบ) เลือกทุกแถวในทุก grid ย่อย
    document.querySelectorAll('.select-all-in-section').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var section = cb.closest('.table-diff');
        if (!section) return;
        section.querySelectorAll('.row-select').forEach(function (rowCb) {
          rowCb.checked = cb.checked;
        });
        section.querySelectorAll('.select-all-in-grid').forEach(function (gridCb) {
          gridCb.checked = cb.checked;
        });
      });
    });

    document.querySelectorAll('.apply-selected-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var section = btn.closest('.table-diff');
        if (!section) return;
        var statusEl = section.querySelector('.section-status');
        var checked = Array.prototype.slice.call(section.querySelectorAll('.row-select:checked'));

        if (checked.length === 0) {
          if (statusEl) statusEl.textContent = 'กรุณาเลือกรายการที่ต้องการก่อน';
          return;
        }
        var hasRisky = checked.some(function (cb) {
          return !!cb.closest('.diff-row').dataset.riskyNote;
        });
        var warning = 'จะรัน ' + checked.length + ' รายการกับฐานข้อมูล "' + btn.dataset.database + '" ทันที\n\n'
          + 'การกระทำนี้ย้อนกลับไม่ได้ กรุณาตรวจสอบว่าได้ backup ข้อมูลแล้ว และได้กด "ดู SQL" ตรวจสอบคำสั่งทุกแถวที่เลือกแล้ว'
          + (hasRisky ? '\n\n⚠ มีรายการที่ระบบเดาวิธีแปลง/backfill ข้อมูลให้ (badge "ตรวจสอบก่อนรัน") กรุณาตรวจสอบ SQL ให้แน่ใจว่าถูกต้องกับข้อมูลจริง' : '')
          + '\n\nยืนยันรันหรือไม่?';
        if (!confirm(warning)) {
          return;
        }

        var items = checked.map(function (cb) {
          var row = cb.closest('.diff-row');
          var statements = [];
          try { statements = JSON.parse(row.dataset.statements); } catch (e) { statements = []; }
          return { id: row.id, database: row.dataset.database, statements: statements };
        });

        btn.disabled = true;
        var originalText = btn.textContent;
        btn.textContent = 'กำลังทำงาน...';
        if (statusEl) statusEl.textContent = '';

        // เคลียร์ error เดิมของแถวที่เลือกใหม่ก่อนยิงซ้ำ
        checked.forEach(function (cb) {
          var row = cb.closest('.diff-row');
          row.classList.remove('diff-row-error');
          var resultEl = row.querySelector('.row-result');
          if (resultEl) resultEl.textContent = '';
        });

        fetch('apply_batch.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ csrf_token: csrfToken, items: items })
        })
          .then(function (res) { return res.json(); })
          .then(function (data) {
            btn.disabled = false;
            btn.textContent = originalText;

            if (data.error) {
              if (statusEl) statusEl.textContent = 'เกิดข้อผิดพลาด: ' + data.error;
              return;
            }

            var okCount = 0, failCount = 0;
            (data.results || []).forEach(function (result) {
              var row = document.getElementById(result.id);
              if (!row) return;
              if (result.success) {
                okCount++;
                row.classList.add('diff-row-fading');
                setTimeout(function () {
                  var grid = row.closest('table');
                  row.remove();
                  // ถ้า grid ย่อยว่างแล้ว ให้ซ่อนทั้งกล่อง (รวม heading กับ wrapper)
                  if (grid && !grid.querySelector('tbody tr')) {
                    var wrap = grid.closest('.diff-table-wrap');
                    var heading = wrap && wrap.previousElementSibling && wrap.previousElementSibling.tagName === 'H3'
                      ? wrap.previousElementSibling : null;
                    if (heading) heading.remove();
                    if (wrap) wrap.remove();
                  }
                  // ถ้าทั้ง section ไม่มีแถวเหลือแล้ว ให้แสดงข้อความสำเร็จแทน
                  if (!section.querySelector('.row-select')) {
                    section.classList.add('table-diff-done');
                    var actions = section.querySelector('.table-diff-actions');
                    if (actions) actions.innerHTML = '<span class="alert alert-success" style="margin:0;padding:4px 10px;">✓ ตารางนี้ตรงกันแล้ว</span>';
                  }
                }, 350);
              } else {
                failCount++;
                row.classList.add('diff-row-error');
                var resultEl = row.querySelector('.row-result');
                if (resultEl) resultEl.textContent = '✗ ' + result.error;
                var cb = row.querySelector('.row-select');
                if (cb) cb.checked = false;
              }
            });

            if (statusEl) {
              statusEl.textContent = 'สำเร็จ ' + okCount + ' รายการ' + (failCount ? ', ล้มเหลว ' + failCount + ' รายการ (ดูรายละเอียดในแถว)' : '');
            }
          })
          .catch(function () {
            btn.disabled = false;
            btn.textContent = originalText;
            if (statusEl) statusEl.textContent = 'ส่งคำขอไม่สำเร็จ กรุณาลองใหม่';
          });
      });
    });
  })();

  // สลับการแสดงผลช่องกรอกในตาราง mapping ตามประเภทที่เลือก (column / expr / null / skip)
  document.querySelectorAll('.map-type-select').forEach(function (sel) {
    function sync() {
      var row = sel.closest('tr');
      if (!row) return;
      var colSelect = row.querySelector('select[name^="map_value_column"]');
      var exprInput = row.querySelector('input[name^="map_value_expr"]');
      if (colSelect) colSelect.style.display = sel.value === 'column' ? '' : 'none';
      if (exprInput) exprInput.style.display = sel.value === 'expr' ? '' : 'none';
    }
    sel.addEventListener('change', sync);
    sync();
  });
})();
