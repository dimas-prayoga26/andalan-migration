{{-- Charts of one connected account, loaded after the page because Meta needs a few seconds to answer. --}}
<style>
    .account-charts {
        --chart-surface: #ffffff;
        --chart-text: #191919;
        --chart-text-muted: #666666;
        --chart-grid: #e7e7e7;
        --chart-series: #257de0;
    }

    [data-theme-version="dark"] .account-charts {
        --chart-surface: #111217;
        --chart-text: #efefef;
        --chart-text-muted: #9c9c9c;
        --chart-grid: #383838;
        --chart-series: #338ced;
    }

    .account-charts .card {
        height: calc(100% - 1.875rem);
        border-radius: 8px;
    }

    .account-chart-plot {
        min-height: 260px;
    }

    .account-charts .apexcharts-tooltip {
        padding: 8px 12px;
        border: 1px solid var(--chart-grid) !important;
        background: var(--chart-surface) !important;
        color: var(--chart-text) !important;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
    }

    .account-charts summary {
        color: var(--chart-text-muted);
        font-size: 13px;
        cursor: pointer;
    }

    .account-chart-table {
        max-height: 240px;
        overflow: auto;
    }
</style>

<div id="accountCharts" class="account-charts" data-charts-url="{{ route('cms.social-media-hub.charts', ['socialMediaAccount' => $account, 'days' => $days]) }}">
    <p id="accountChartsStatus" class="text-muted" role="status">Loading charts&hellip;</p>
    <div id="accountChartsGrid" class="row"></div>
</div>

@push('scripts')
    @php($apexChartsPath = public_path('assets/vendor/apexcharts/dist/apexcharts.min.js'))
    <script src="{{ asset('assets/vendor/apexcharts/dist/apexcharts.min.js') }}?v={{ file_exists($apexChartsPath) ? filemtime($apexChartsPath) : time() }}"></script>
    <script>
        (function () {
            var root = document.getElementById('accountCharts');
            var status = document.getElementById('accountChartsStatus');
            var grid = document.getElementById('accountChartsGrid');
            var charts = [];

            function element(tag, className, text) {
                var node = document.createElement(tag);
                node.className = className || '';
                node.textContent = text || '';

                return node;
            }

            function color(name) {
                return getComputedStyle(root).getPropertyValue('--chart-' + name).trim();
            }

            function number(value) {
                return Number(value).toLocaleString('en-US', { maximumFractionDigits: 1 });
            }

            function tooltip(chart, index) {
                var point = chart.points[index];
                var box = element('div');
                box.append(element('div', 'fs-12', point.label), element('strong', '', number(point.value) + ' ' + chart.unit));

                if (point.detail) {
                    box.append(element('div', 'fs-12', point.detail));
                }

                return box.innerHTML;
            }

            /** Axis limits on round numbers, with about four steps. */
            function roundScale(lowest, highest, wholeSteps) {
                var rough = Math.max((highest - lowest) / 4, wholeSteps ? 1 : 0.1);
                var power = Math.pow(10, Math.floor(Math.log10(rough)));
                var step = [1, 2, 5, 10].map(function (factor) { return factor * power; }).find(function (size) { return size >= rough; });
                var min = Math.floor(lowest / step) * step;
                var max = Math.ceil(highest / step) * step;

                return { min: min, max: max, tickAmount: Math.round((max - min) / step) };
            }

            function options(chart) {
                var isLine = chart.type === 'line';
                var isBar = chart.type === 'bar';
                var isWhole = chart.points.every(function (point) { return Number.isInteger(point.value); });
                var labels = { style: { colors: color('text-muted'), fontSize: '12px' } };
                var values = chart.points.map(function (point) { return point.value; });
                var highest = Math.max.apply(null, values);
                var lowest = Math.min.apply(null, values);
                var valueAxis = { labels: Object.assign({ formatter: number }, labels) };

                if (chart.id === 'followers' || chart.id === 'following') {
                    Object.assign(valueAxis, roundScale(Math.max(0, lowest - 1), highest + 1, true));
                } else {
                    Object.assign(valueAxis, roundScale(0, Math.max(highest * 1.1, isWhole ? 1 : 0.1), isWhole));
                }

                return {
                    chart: {
                        type: isLine ? 'line' : 'bar',
                        height: 260,
                        toolbar: { show: false },
                        zoom: { enabled: false },
                        animations: { enabled: false },
                        fontFamily: 'inherit',
                        background: 'transparent'
                    },
                    series: [{ name: chart.title, data: values }],
                    colors: [color('series')],
                    stroke: isLine ? { width: 2, curve: 'straight', lineCap: 'round' } : { show: false, width: 0 },
                    markers: { size: isLine && values.length === 1 ? 5 : 0, strokeColors: color('surface'), strokeWidth: 2, hover: { size: 5 } },
                    plotOptions: {
                        bar: {
                            horizontal: isBar,
                            columnWidth: values.length > 40 ? '80%' : '45%',
                            barHeight: '24px',
                            borderRadius: values.length > 40 ? 0 : 4,
                            borderRadiusApplication: 'end',
                            dataLabels: { position: 'top' }
                        }
                    },
                    dataLabels: {
                        enabled: !isLine && values.length <= 12,
                        formatter: number,
                        offsetX: isBar ? 32 : 0,
                        offsetY: isBar ? 0 : -20,
                        style: { colors: [color('text')], fontSize: '12px', fontWeight: 500 }
                    },
                    grid: { borderColor: color('grid'), strokeDashArray: 0 },
                    xaxis: {
                        categories: chart.points.map(function (point) { return point.label; }),
                        min: isBar ? valueAxis.min : undefined,
                        max: isBar ? valueAxis.max : undefined,
                        tickAmount: isBar ? valueAxis.tickAmount : (values.length <= 12 ? undefined : 6),
                        tickPlacement: 'on',
                        labels: Object.assign({
                            rotate: 0,
                            hideOverlappingLabels: true,
                            formatter: isBar ? number : function (label) { return String(label || '').replace(/ \d{4}$/, ''); }
                        }, labels),
                        axisBorder: { color: color('grid') },
                        axisTicks: { show: false },
                        tooltip: { enabled: false }
                    },
                    yaxis: isBar ? { labels: labels } : valueAxis,
                    legend: { show: false },
                    tooltip: { custom: function (context) { return tooltip(chart, context.dataPointIndex); } }
                };
            }

            function table(chart) {
                var details = element('details', 'mt-2');
                var wrapper = element('div', 'account-chart-table mt-2');
                var tableElement = element('table', 'table table-sm mb-0');
                var body = document.createElement('tbody');

                chart.points.forEach(function (point) {
                    var row = document.createElement('tr');
                    row.append(element('td', '', point.label), element('td', 'text-end', number(point.value)));

                    if (chart.points.some(function (other) { return other.detail; })) {
                        row.append(element('td', 'text-end text-muted', point.detail));
                    }

                    body.append(row);
                });

                tableElement.append(body);
                wrapper.append(tableElement);
                details.append(element('summary', '', 'View as table'), wrapper);

                return details;
            }

            function show(chart) {
                var column = element('div', 'col-xl-6');
                var card = element('div', 'card');
                var header = element('div', 'card-header border-0 pb-0 d-block');
                var body = element('div', 'card-body pt-2');
                header.append(element('h4', 'card-title mb-1', chart.title), element('p', 'mb-0 text-muted fs-13', chart.note));
                card.append(header, body);
                column.append(card);
                grid.append(column);

                if (chart.points.length === 0) {
                    body.append(element('p', 'text-muted mb-0 py-4 text-center', 'No figures yet.'));

                    return;
                }

                var plot = element('div', 'account-chart-plot');
                body.append(plot, table(chart));
                var instance = new ApexCharts(plot, options(chart));
                instance.render();
                charts.push({ data: chart, instance: instance });
            }

            fetch(root.getAttribute('data-charts-url'), { headers: { Accept: 'application/json' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error();
                    }

                    return response.json();
                })
                .then(function (result) {
                    status.textContent = result.errors.join(' ');
                    status.className = result.errors.length > 0 ? 'alert alert-warning' : 'd-none';
                    result.charts.forEach(show);
                })
                .catch(function () {
                    status.textContent = 'The charts could not be loaded. Reload the page to try again.';
                    status.className = 'alert alert-danger';
                });

            new MutationObserver(function () {
                charts.forEach(function (chart) {
                    chart.instance.updateOptions(options(chart.data), true, false);
                });
            }).observe(document.body, { attributes: true, attributeFilter: ['data-theme-version'] });
        })();
    </script>
@endpush
