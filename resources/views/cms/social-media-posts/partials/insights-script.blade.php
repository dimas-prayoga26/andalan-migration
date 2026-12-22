{{-- Fills the Insights column after the page is shown, a few posts at a time and only for rows on screen. --}}
<script>
    (function () {
        var MAX_PARALLEL_REQUESTS = 3;
        var modalElement = document.getElementById('postInsightsModal');
        var buttons = Array.prototype.slice.call(document.querySelectorAll('[data-insights-url]'));
        var insightsByButton = new Map();
        var waitingButtons = [];
        var runningRequests = 0;

        if (!modalElement || buttons.length === 0) {
            return;
        }

        function showText(button, text, title) {
            var label = document.createElement('span');
            label.className = 'text-muted';
            label.textContent = text;
            button.replaceChildren(label);
            button.title = title || '';
        }

        function showHeadline(button, headline) {
            button.replaceChildren.apply(button, headline.map(function (metric) {
                var figure = document.createElement('span');
                var icon = document.createElement('i');
                figure.className = 'posts-insight-figure';
                figure.title = metric.label;
                icon.className = metric.icon;
                icon.setAttribute('aria-hidden', 'true');
                figure.append(icon, metric.value);
                figure.setAttribute('aria-label', metric.label + ': ' + metric.value);
                return figure;
            }));
            button.title = 'See all insights';
        }

        function load(button) {
            runningRequests++;
            button.disabled = true;
            showText(button, 'Loading…');

            fetch(button.getAttribute('data-insights-url'), { headers: { Accept: 'application/json' } })
                .then(function (response) {
                    return response.json().then(function (body) {
                        return response.ok ? { insights: body } : { message: body.message };
                    });
                })
                .catch(function () {
                    return {};
                })
                .then(function (result) {
                    if (!result.insights) {
                        button.disabled = false;
                        showText(button, 'Try again', result.message || 'The insights could not be loaded.');
                        return;
                    }

                    if (result.insights.metrics.length === 0) {
                        showText(button, 'No data yet');
                        return;
                    }

                    insightsByButton.set(button, result.insights.metrics);
                    button.disabled = false;

                    if (result.insights.headline.length > 0) {
                        showHeadline(button, result.insights.headline);
                    } else {
                        showText(button, 'View');
                    }
                })
                .finally(function () {
                    runningRequests--;
                    loadNext();
                });
        }

        function loadNext() {
            while (runningRequests < MAX_PARALLEL_REQUESTS && waitingButtons.length > 0) {
                load(waitingButtons.shift());
            }
        }

        function enqueue(button) {
            waitingButtons.push(button);
            loadNext();
        }

        function openDetails(button) {
            document.getElementById('postInsightsModalLabel').textContent = button.getAttribute('data-insights-title');
            document.getElementById('postInsightsSubtitle').textContent = button.getAttribute('data-insights-subtitle');
            var metricList = document.getElementById('postInsightsMetrics');
            metricList.replaceChildren.apply(metricList, insightsByButton.get(button).map(function (metric) {
                var column = document.createElement('div');
                var card = document.createElement('div');
                var label = document.createElement('div');
                var value = document.createElement('div');
                column.className = 'col-6';
                card.className = 'posts-insight-metric';
                label.className = 'text-muted fs-13';
                label.textContent = metric.label;
                value.className = 'posts-insight-value';
                value.textContent = metric.value;
                card.append(label, value);
                column.append(card);
                return column;
            }));
            bootstrap.Modal.getOrCreateInstance(modalElement).show();
        }

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                if (insightsByButton.has(button)) {
                    openDetails(button);
                } else {
                    enqueue(button);
                }
            });
        });

        if (!('IntersectionObserver' in window)) {
            buttons.forEach(enqueue);
            return;
        }

        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    observer.unobserve(entry.target);
                    enqueue(entry.target);
                }
            });
        }, { rootMargin: '200px' });

        buttons.forEach(function (button) {
            observer.observe(button);
        });
    })();
</script>
