/**
 * CVMS Phase 8: Admin Portal Progressive Enhancement (CSP-safe external JS).
 * Covers mobile sidebar toggle, M-13 live metrics & Canvas charts, M-20 report charts/print,
 * and M-21 immutable audit JSON diff drawer without inline scripts or HTML injection.
 */
(function () {
  'use strict';

  function byId(id) {
    return document.getElementById(id);
  }

  function initSidebarToggle() {
    var btn = byId('admin-sidebar-toggle');
    var sidebar = byId('adminSidebar');
    var backdrop = byId('adminSidebarBackdrop');
    if (!btn || !sidebar) return;

    function setOpen(open) {
      sidebar.classList.toggle('is-open', open);
      if (backdrop) backdrop.classList.toggle('is-open', open);
    }

    btn.addEventListener('click', function () {
      setOpen(!sidebar.classList.contains('is-open'));
    });
    if (backdrop) {
      backdrop.addEventListener('click', function () {
        setOpen(false);
      });
    }
  }

  function drawBarChart(canvas, items, labelKey, valueKey, barColor) {
    if (!canvas || !canvas.getContext) return;
    var ctx = canvas.getContext('2d');
    var w = canvas.width;
    var h = canvas.height;
    ctx.clearRect(0, 0, w, h);

    var padL = 38;
    var padR = 14;
    var padT = 18;
    var padB = 34;
    var plotW = w - padL - padR;
    var plotH = h - padT - padB;

    // Grid lines
    ctx.strokeStyle = '#e2e8f0';
    ctx.lineWidth = 1;
    var maxVal = 1;
    items.forEach(function (it) {
      var v = Number(it[valueKey] || 0);
      if (v > maxVal) maxVal = v;
    });

    ctx.fillStyle = '#64748b';
    ctx.font = '11px system-ui, -apple-system, sans-serif';
    ctx.textAlign = 'right';
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (plotH * g) / 4;
      ctx.beginPath();
      ctx.moveTo(padL, gy);
      ctx.lineTo(w - padR, gy);
      ctx.stroke();
      var tickVal = Math.round(maxVal * (1 - g / 4));
      ctx.fillText(String(tickVal), padL - 6, gy + 4);
    }

    if (!items.length) {
      ctx.textAlign = 'center';
      ctx.fillText('No database records in selected range', w / 2, h / 2);
      return;
    }

    var step = plotW / items.length;
    var barW = Math.max(8, Math.min(34, step * 0.62));
    ctx.textAlign = 'center';

    items.forEach(function (it, idx) {
      var v = Number(it[valueKey] || 0);
      var barH = (v / maxVal) * plotH;
      var x = padL + idx * step + (step - barW) / 2;
      var y = padT + plotH - barH;

      ctx.fillStyle = barColor;
      ctx.fillRect(x, y, barW, barH);

      if (v > 0) {
        ctx.fillStyle = '#0f172a';
        ctx.fillText(String(v), x + barW / 2, Math.max(12, y - 4));
      }

      // Skip every other x-label when crowded
      if (items.length <= 10 || idx % 2 === 0 || idx === items.length - 1) {
        var lbl = String(it[labelKey] || '');
        if (lbl.length > 10) lbl = lbl.slice(0, 9) + '…';
        ctx.fillStyle = '#475569';
        ctx.fillText(lbl, x + barW / 2, h - 12);
      }
    });
  }

  function drawMultiTrendChart(canvas, items) {
    if (!canvas || !canvas.getContext) return;
    var ctx = canvas.getContext('2d');
    var w = canvas.width;
    var h = canvas.height;
    ctx.clearRect(0, 0, w, h);

    var padL = 38;
    var padR = 14;
    var padT = 24;
    var padB = 34;
    var plotW = w - padL - padR;
    var plotH = h - padT - padB;

    var maxVal = 1;
    items.forEach(function (it) {
      var m = Math.max(Number(it.in || 0), Number(it.out || 0), Number(it.failed || 0));
      if (m > maxVal) maxVal = m;
    });

    ctx.strokeStyle = '#e2e8f0';
    ctx.lineWidth = 1;
    ctx.fillStyle = '#64748b';
    ctx.font = '11px system-ui, -apple-system, sans-serif';
    ctx.textAlign = 'right';
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (plotH * g) / 4;
      ctx.beginPath();
      ctx.moveTo(padL, gy);
      ctx.lineTo(w - padR, gy);
      ctx.stroke();
      ctx.fillText(String(Math.round(maxVal * (1 - g / 4))), padL - 6, gy + 4);
    }

    // Legend
    var legend = [
      { label: 'IN', color: '#15803d', x: padL + 8 },
      { label: 'OUT', color: '#0369a1', x: padL + 56 },
      { label: 'FAILED', color: '#b91c1c', x: padL + 114 }
    ];
    ctx.textAlign = 'left';
    legend.forEach(function (lg) {
      ctx.fillStyle = lg.color;
      ctx.fillRect(lg.x, 6, 10, 10);
      ctx.fillStyle = '#334155';
      ctx.fillText(lg.label, lg.x + 14, 15);
    });

    if (!items.length) return;

    var step = plotW / items.length;
    var subW = Math.max(4, Math.min(11, (step * 0.72) / 3));
    ctx.textAlign = 'center';

    items.forEach(function (it, idx) {
      var baseX = padL + idx * step + (step - subW * 3) / 2;
      var vals = [
        { v: Number(it.in || 0), c: '#15803d' },
        { v: Number(it.out || 0), c: '#0369a1' },
        { v: Number(it.failed || 0), c: '#b91c1c' }
      ];
      vals.forEach(function (pair, j) {
        var bh = (pair.v / maxVal) * plotH;
        ctx.fillStyle = pair.c;
        ctx.fillRect(baseX + j * subW, padT + plotH - bh, subW - 1, bh);
      });
      if (items.length <= 10 || idx % 2 === 0 || idx === items.length - 1) {
        ctx.fillStyle = '#475569';
        ctx.fillText(String(it.label || ''), padL + idx * step + step / 2, h - 12);
      }
    });
  }

  function renderCategoryBars(container, list) {
    if (!container) return;
    while (container.firstChild) {
      container.removeChild(container.firstChild);
    }
    var maxCat = 1;
    (list || []).forEach(function (c) {
      if (Number(c.count || 0) > maxCat) maxCat = Number(c.count || 0);
    });

    (list || []).forEach(function (c) {
      var row = document.createElement('div');
      row.className = 'admin-cat-row';

      var lbl = document.createElement('div');
      lbl.textContent = String(c.label || c.code || '');

      var track = document.createElement('div');
      track.className = 'admin-cat-track';
      var fill = document.createElement('div');
      fill.className = 'admin-cat-fill';
      var pct = Math.round((Number(c.count || 0) / maxCat) * 100);
      fill.style.width = pct + '%';
      track.appendChild(fill);

      var val = document.createElement('div');
      val.className = 'mono';
      val.style.textAlign = 'right';
      val.style.fontWeight = '700';
      val.textContent = String(c.count || 0);

      row.appendChild(lbl);
      row.appendChild(track);
      row.appendChild(val);
      container.appendChild(row);
    });
  }

  function initDashboard() {
    var dash = byId('admin-dashboard-app');
    if (!dash) return;

    var charts = {};
    try {
      charts = JSON.parse(dash.getAttribute('data-charts') || '{}');
    } catch (e) {
      charts = {};
    }
    var activePeriod = 'daily';
    var periodCanvas = byId('chart-visitor-period');
    var trendCanvas = byId('chart-entry-exit');
    var catContainer = byId('category-bars-container');
    var periodHeading = byId('visitor-period-heading');
    var periodBtns = dash.querySelectorAll('[data-chart-period]');

    function renderAllCharts() {
      var series = charts.daily_visitors || [];
      var title = 'Daily Visitor Applications (Last 14 Days)';
      if (activePeriod === 'weekly') {
        series = charts.weekly_visitors || [];
        title = 'Weekly Visitor Applications (Last 8 Weeks)';
      } else if (activePeriod === 'monthly') {
        series = charts.monthly_visitors || [];
        title = 'Monthly Visitor Applications (Last 6 Months)';
      }
      if (periodHeading) periodHeading.textContent = title;
      drawBarChart(periodCanvas, series, 'label', 'count', '#1b365d');
      drawMultiTrendChart(trendCanvas, charts.entry_exit_trends || []);
      renderCategoryBars(catContainer, charts.category_distribution || []);
    }

    periodBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        activePeriod = btn.getAttribute('data-chart-period') || 'daily';
        periodBtns.forEach(function (b) {
          b.className = (b === btn) ? 'cvms-btn cvms-btn--primary cvms-btn--sm' : 'cvms-btn cvms-btn--secondary cvms-btn--sm';
        });
        renderAllCharts();
      });
    });

    renderAllCharts();

    var refreshBtn = byId('btn-dash-refresh');
    var refreshBadge = byId('dash-refresh-badge');
    var updatedAtEl = byId('dash-updated-at');
    var metricsUrl = dash.getAttribute('data-metrics-url') || '';

    function refreshLiveMetrics() {
      if (!metricsUrl) return;
      if (refreshBtn) refreshBtn.disabled = true;
      fetch(metricsUrl, { credentials: 'same-origin' })
        .then(function (resp) {
          if (resp.status === 401) {
            window.location.reload();
            return null;
          }
          return resp.json();
        })
        .then(function (payload) {
          if (!payload || !payload.ok) return;
          var ov = payload.overview || {};
          dash.querySelectorAll('[data-kpi]').forEach(function (el) {
            var key = el.getAttribute('data-kpi');
            if (key && Object.prototype.hasOwnProperty.call(ov, key)) {
              el.textContent = String(ov[key]);
            }
          });
          if (updatedAtEl && ov.generated_at_local) {
            updatedAtEl.textContent = String(ov.generated_at_local);
          }
          if (refreshBadge) {
            refreshBadge.className = 'cvms-badge cvms-badge--success';
          }
          if (payload.charts) {
            charts = payload.charts;
            renderAllCharts();
          }
        })
        .catch(function () {
          if (refreshBadge) {
            refreshBadge.className = 'cvms-badge cvms-badge--warn';
          }
        })
        .finally(function () {
          if (refreshBtn) refreshBtn.disabled = false;
        });
    }

    if (refreshBtn) {
      refreshBtn.addEventListener('click', refreshLiveMetrics);
    }
    setInterval(refreshLiveMetrics, 30000);
  }

  function initReports() {
    var reportApp = byId('admin-reports-app');
    if (!reportApp) return;

    var chartCanvas = byId('chart-report-bar');
    if (chartCanvas) {
      try {
        var series = JSON.parse(reportApp.getAttribute('data-report-chart') || '[]');
        drawBarChart(chartCanvas, series, 'label', 'value', '#1b365d');
      } catch (e) {
        drawBarChart(chartCanvas, [], 'label', 'value', '#1b365d');
      }
    }

    var printBtn = byId('btn-print-report');
    if (printBtn) {
      printBtn.addEventListener('click', function () {
        window.print();
      });
    }
  }

  function initAuditDrawer() {
    var drawer = byId('auditDiffDrawer');
    if (!drawer) return;

    var metaEl = byId('audit-drawer-meta');
    var reasonEl = byId('audit-drawer-reason');
    var oldPre = byId('audit-drawer-old');
    var newPre = byId('audit-drawer-new');

    function formatJsonPretty(raw) {
      if (!raw || raw === 'null') return '(none)';
      try {
        return JSON.stringify(JSON.parse(raw), null, 2);
      } catch (e) {
        return String(raw);
      }
    }

    document.addEventListener('click', function (e) {
      var trigger = e.target.closest('[data-audit-diff]');
      if (trigger) {
        if (metaEl) metaEl.textContent = trigger.getAttribute('data-audit-meta') || '';
        if (reasonEl) reasonEl.textContent = trigger.getAttribute('data-audit-reason') || '—';
        if (oldPre) oldPre.textContent = formatJsonPretty(trigger.getAttribute('data-audit-old') || '');
        if (newPre) newPre.textContent = formatJsonPretty(trigger.getAttribute('data-audit-new') || '');
        drawer.classList.add('is-open');
        return;
      }

      if (e.target.closest('[data-close-audit-drawer]') || e.target === drawer) {
        drawer.classList.remove('is-open');
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    initSidebarToggle();
    initDashboard();
    initReports();
    initAuditDrawer();
  });
})();
