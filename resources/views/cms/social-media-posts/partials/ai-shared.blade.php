{{-- Requests, live progress and small elements shared by the AI caption and AI image panels. --}}
@push('scripts')
    <script>
        window.postAi = (function () {
            var csrfMeta = document.querySelector('meta[name="csrf-token"]');

            function failure(response, payload) {
                if (payload.errors) {
                    return new Error(payload.errors[Object.keys(payload.errors)[0]][0]);
                }

                if (response.status === 419) {
                    return new Error('Your session has expired. Reload the page and try again.');
                }

                if (response.status === 429) {
                    return new Error('Too many AI requests in a short time. Try again in a minute.');
                }

                return new Error(payload.message || 'The request failed. Try again.');
            }

            // The answer comes as one JSON object per line: drafts first, then the result or a message about what went wrong.
            function readAnswer(response, onDraft) {
                var reader = response.body.getReader();
                var decoder = new TextDecoder();
                var unfinishedLine = '';
                var answer = null;

                function readLine(line) {
                    var payload;

                    try {
                        payload = JSON.parse(line);
                    } catch (error) {
                        return;
                    }

                    if (payload && payload.draft !== undefined) {
                        onDraft(payload.draft);
                    } else {
                        answer = payload;
                    }
                }

                function readNext() {
                    return reader.read().then(function (chunk) {
                        var lines = (unfinishedLine + decoder.decode(chunk.value || new Uint8Array(), { stream: !chunk.done })).split('\n');

                        unfinishedLine = lines.pop();
                        lines.forEach(readLine);

                        if (!chunk.done) {
                            return readNext();
                        }

                        readLine(unfinishedLine);

                        if (!answer || answer.message) {
                            throw failure(response, answer || {});
                        }

                        return answer;
                    });
                }

                return readNext();
            }

            function request(url, body, onDraft) {
                return fetch(url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfMeta ? csrfMeta.content : '',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    credentials: 'same-origin',
                    body: body
                }).catch(function () {
                    throw new Error('The CMS could not be reached. Check your connection and try again.');
                }).then(function (response) {
                    if (response.ok) {
                        return readAnswer(response, onDraft);
                    }

                    return response.json().catch(function () {
                        return {};
                    }).then(function (payload) {
                        throw failure(response, payload);
                    });
                });
            }

            function progress(id) {
                var box = document.getElementById(id);
                var message = box.querySelector('.post-ai-progress-message');
                var seconds = box.querySelector('.post-ai-progress-seconds');
                var bar = box.querySelector('.progress-bar');
                var timer = null;

                function update(text, fraction) {
                    if (message.textContent !== text) {
                        message.textContent = text;
                    }

                    bar.style.width = Math.round(Math.min(Math.max(fraction, 0.03), 1) * 100) + '%';
                }

                return {
                    start: function (text) {
                        var startedAt = Date.now();

                        function showSeconds() {
                            seconds.textContent = Math.floor((Date.now() - startedAt) / 1000) + 's';
                        }

                        window.clearInterval(timer);
                        timer = window.setInterval(showSeconds, 1000);
                        showSeconds();
                        update(text, 0);
                        box.classList.remove('d-none');
                    },
                    update: update,
                    stop: function () {
                        window.clearInterval(timer);
                        box.classList.add('d-none');
                    }
                };
            }

            function element(tag, className, text) {
                var node = document.createElement(tag);

                node.className = className || '';

                if (text !== undefined) {
                    node.textContent = text;
                }

                return node;
            }

            function actionButton(className, text, onClick) {
                var button = element('button', 'btn btn-sm ' + className, text);

                button.type = 'button';
                button.addEventListener('click', onClick);

                return button;
            }

            function versionSwitcher(option, onChange) {
                var bar = element('div', 'd-flex align-items-center gap-2 mt-2');
                var previous = actionButton('btn-light px-2 py-1', '‹', function () {
                    option.current -= 1;
                    onChange();
                });
                var next = actionButton('btn-light px-2 py-1', '›', function () {
                    option.current += 1;
                    onChange();
                });

                previous.setAttribute('aria-label', 'Previous version');
                next.setAttribute('aria-label', 'Next version');
                previous.disabled = option.current === 0;
                next.disabled = option.current === option.versions.length - 1;
                bar.append(previous, element('span', 'fs-12 text-muted', 'Version ' + (option.current + 1) + ' of ' + option.versions.length), next);

                return bar;
            }

            // A hidden form that asks what should change, and the button that opens it.
            function revision(id, labelText, placeholder, maxLength, onSubmit) {
                var form = element('div', 'mt-3 d-none');
                var label = element('label', 'form-label fs-13', labelText);
                var input = element('textarea', 'form-control');
                var button = actionButton('btn-light', 'Revise', function () {
                    var isOpen = !form.classList.toggle('d-none');

                    button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

                    if (isOpen) {
                        input.focus();
                    }
                });

                input.id = id;
                input.rows = 3;
                input.maxLength = maxLength;
                input.placeholder = placeholder;
                label.htmlFor = id;
                button.setAttribute('aria-expanded', 'false');
                form.append(label, input, actionButton('btn-primary mt-2', 'Generate revision', function () {
                    onSubmit(input.value);
                }));

                return { form: form, button: button };
            }

            // The panels keep their options only until the form comes back with a validation error.
            function storage(key, mayRestore) {
                return {
                    save: function (state) {
                        try {
                            window.sessionStorage.setItem(key, JSON.stringify(state));
                        } catch (error) {
                            // Without storage the options are only lost when the form reloads.
                        }
                    },
                    restore: function () {
                        try {
                            if (mayRestore) {
                                return JSON.parse(window.sessionStorage.getItem(key) || 'null');
                            }

                            window.sessionStorage.removeItem(key);
                        } catch (error) {
                            // Start with an empty panel.
                        }

                        return null;
                    }
                };
            }

            function showError(box, message) {
                box.textContent = message || '';
                box.classList.toggle('d-none', !message);
            }

            function connectPanel(toggle, panel, onOpen) {
                function setOpen(isOpen) {
                    panel.classList.toggle('d-none', !isOpen);
                    toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                }

                toggle.addEventListener('click', function () {
                    var willOpen = panel.classList.contains('d-none');

                    setOpen(willOpen);

                    if (willOpen) {
                        onOpen();
                    }
                });

                return setOpen;
            }

            return {
                request: request,
                progress: progress,
                element: element,
                actionButton: actionButton,
                versionSwitcher: versionSwitcher,
                revision: revision,
                storage: storage,
                showError: showError,
                connectPanel: connectPanel
            };
        })();
    </script>
@endpush
