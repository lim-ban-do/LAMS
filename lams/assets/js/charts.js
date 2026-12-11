/**
 * Chart.js 4 renderers reading JSON data islands embedded by PHP pages.
 */
(function () {
    'use strict';

    if (typeof window.Chart !== 'function') {
        document.querySelectorAll('.lams-chart-box').forEach(function (box) {
            const note = document.createElement('div');
            note.className = 'lams-empty-state small';
            note.textContent = 'Chart.js library could not be loaded (offline mode). Table records remain available.';
            box.appendChild(note);
        });
        return;
    }

    window.Chart.defaults.font.family = '"Public Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif';
    window.Chart.defaults.font.size = 12;
    window.Chart.defaults.color = '#475569';

    function readJson(id) {
        const el = document.getElementById(id);
        if (!el) return null;
        try {
            return JSON.parse(el.textContent || '{}');
        } catch (err) {
            return null;
        }
    }

    // Dashboard: Daily hourly attendance chart
    const dailyCanvas = document.getElementById('dailyAttendanceChart');
    const dailyData = readJson('dailyChartPayload');
    if (dailyCanvas && dailyData && Array.isArray(dailyData.labels)) {
        new window.Chart(dailyCanvas, {
            type: 'bar',
            data: {
                labels: dailyData.labels,
                datasets: [
                    {
                        label: 'Entries',
                        data: dailyData.entries || [],
                        backgroundColor: '#1d4ed8',
                        borderRadius: 3,
                        maxBarThickness: 22
                    },
                    {
                        label: 'Exits',
                        data: dailyData.exits || [],
                        backgroundColor: '#94a3b8',
                        borderRadius: 3,
                        maxBarThickness: 22
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: { boxWidth: 10, boxHeight: 10, usePointStyle: false }
                    }
                },
                scales: {
                    x: { grid: { display: false }, border: { color: '#e2e8f0' } },
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        grid: { color: '#eef2f6' },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // Dashboard: Weekly 7-day attendance chart
    const weeklyCanvas = document.getElementById('weeklyAttendanceChart');
    const weeklyData = readJson('weeklyChartPayload');
    if (weeklyCanvas && weeklyData && Array.isArray(weeklyData.labels)) {
        new window.Chart(weeklyCanvas, {
            type: 'bar',
            data: {
                labels: weeklyData.labels,
                datasets: [
                    {
                        label: 'Entries',
                        data: weeklyData.entries || [],
                        backgroundColor: '#0f172a',
                        borderRadius: 3,
                        maxBarThickness: 26
                    },
                    {
                        label: 'Exits',
                        data: weeklyData.exits || [],
                        backgroundColor: '#64748b',
                        borderRadius: 3,
                        maxBarThickness: 26
                    },
                    {
                        label: 'Denied',
                        data: weeklyData.denied || [],
                        type: 'line',
                        borderColor: '#dc2626',
                        backgroundColor: '#dc2626',
                        tension: 0.25,
                        pointRadius: 3,
                        borderWidth: 2
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: { boxWidth: 10, boxHeight: 10 }
                    }
                },
                scales: {
                    x: { grid: { display: false }, border: { color: '#e2e8f0' } },
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        grid: { color: '#eef2f6' },
                        border: { display: false }
                    }
                }
            }
        });
    }

    // Reports page: summary bar chart for daily / weekly / monthly reports
    const reportCanvas = document.getElementById('reportSummaryChart');
    const reportData = readJson('reportChartPayload');
    if (reportCanvas && reportData && Array.isArray(reportData.labels)) {
        new window.Chart(reportCanvas, {
            type: 'bar',
            data: {
                labels: reportData.labels,
                datasets: [
                    {
                        label: 'Entries',
                        data: reportData.entries || [],
                        backgroundColor: '#1d4ed8',
                        borderRadius: 3,
                        maxBarThickness: 28
                    },
                    {
                        label: 'Exits',
                        data: reportData.exits || [],
                        backgroundColor: '#94a3b8',
                        borderRadius: 3,
                        maxBarThickness: 28
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: { boxWidth: 10, boxHeight: 10 }
                    }
                },
                scales: {
                    x: { grid: { display: false }, border: { color: '#e2e8f0' } },
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0 },
                        grid: { color: '#eef2f6' },
                        border: { display: false }
                    }
                }
            }
        });
    }
})();
