{{-- Caption options written by Claude. The fields have no name, so they are never submitted with the post. --}}
<div
    class="post-ai-panel d-none"
    id="postAiPanel"
    data-generate-url="{{ route('cms.social-media-posts.captions.store') }}"
    data-revise-url="{{ route('cms.social-media-posts.captions.revise') }}"
    data-restore="{{ session()->hasOldInput() ? '1' : '0' }}"
    data-max-revision-length="{{ \App\Http\Requests\Cms\SocialMediaCaptionRevisionRequest::MAX_REVISION_LENGTH }}"
>
    @include('cms.social-media-posts.partials.ai-notice')

    <label class="form-label" for="postAiBrief">What is the post about?</label>
    <textarea
        id="postAiBrief"
        class="form-control"
        rows="3"
        maxlength="{{ \App\Http\Requests\Cms\SocialMediaCaptionRequest::MAX_BRIEF_LENGTH }}"
        placeholder="Example: Promo karpet masjid diskon 20% sampai 31 Desember, gaya santai, ajak chat WhatsApp, pakai hashtag."
    ></textarea>
    <div class="form-text">Include the facts, tone and language you want. The chosen accounts are taken into account too.</div>

    <button type="button" class="btn btn-primary btn-sm mt-3" id="postAiGenerate" @disabled(! $isAiConfigured)>
        <i class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></i><span id="postAiGenerateLabel">Generate 3 options</span>
    </button>
    @include('cms.social-media-posts.partials.ai-progress', ['id' => 'postAiProgress'])
    <div class="text-danger fs-13 mt-2 d-none" id="postAiError" role="alert"></div>

    <fieldset class="row g-3 mt-1 d-none" id="postAiOptions"></fieldset>
</div>

@push('scripts')
    <script>
        (function () {
            var ai = window.postAi;
            var element = ai.element;
            var actionButton = ai.actionButton;
            var panel = document.getElementById('postAiPanel');
            var brief = document.getElementById('postAiBrief');
            var generateButton = document.getElementById('postAiGenerate');
            var generateLabel = document.getElementById('postAiGenerateLabel');
            var errorBox = document.getElementById('postAiError');
            var optionsBox = document.getElementById('postAiOptions');
            var content = document.getElementById('postContent');
            var usedBox = document.getElementById('postAiUsed');
            var usedLabel = document.getElementById('postAiUsedLabel');
            var undoButton = document.getElementById('postAiUndo');
            var progress = ai.progress('postAiProgress');
            var storage = ai.storage('cms-post-ai-captions', panel.dataset.restore === '1');
            var isConfigured = !generateButton.disabled;
            var isBusy = false;
            // A caption is about this long, which is only used to fill the progress bar.
            var USUAL_CAPTION_LENGTH = 500;

            // options: [{ angle, versions: [{ caption, request }], current }], used: { option, version, previousText, previousUsed }
            var state = { brief: '', options: [], used: null };

            var setPanelOpen = ai.connectPanel(document.getElementById('postAiToggle'), panel, function () {
                brief.focus();
            });

            function restore() {
                var stored = storage.restore();

                if (stored && Array.isArray(stored.options)) {
                    state = stored;
                    brief.value = state.brief || '';
                    setPanelOpen(brief.value !== '' || state.options.length > 0);
                }
            }

            function setBusy(message) {
                isBusy = Boolean(message);
                generateButton.disabled = isBusy || !isConfigured;
                optionsBox.disabled = isBusy;

                if (isBusy) {
                    progress.start(message);
                } else {
                    progress.stop();
                }
            }

            function setCaption(text) {
                content.value = text;
                content.dispatchEvent(new Event('input', { bubbles: true }));
            }

            function requestCaption(url, fields, onDraft) {
                var body = new FormData();

                Object.keys(fields).forEach(function (name) {
                    body.append(name, fields[name]);
                });
                document.querySelectorAll('.post-account-checkbox:checked').forEach(function (checkbox) {
                    body.append('account_ids[]', checkbox.value);
                });

                return ai.request(url, body, onDraft);
            }

            function isShownVersionUsed(optionIndex) {
                return state.used !== null
                    && state.used.option === optionIndex
                    && state.used.version === state.options[optionIndex].current;
            }

            function useOption(optionIndex) {
                var option = state.options[optionIndex];

                state.used = {
                    option: optionIndex,
                    version: option.current,
                    previousText: content.value,
                    previousUsed: state.used ? { option: state.used.option, version: state.used.version } : null
                };
                setCaption(option.versions[option.current].caption);
                render();
            }

            function undoUse() {
                var used = state.used;

                if (!used) {
                    return;
                }

                state.used = used.previousUsed
                    ? { option: used.previousUsed.option, version: used.previousUsed.version, previousText: null, previousUsed: null }
                    : null;

                if (state.used) {
                    state.options[state.used.option].current = state.used.version;
                }

                setCaption(used.previousText);
                render();
            }

            function reviseOption(optionIndex, revision) {
                var option = state.options[optionIndex];
                var isUsed = isShownVersionUsed(optionIndex);
                var shownCaption = option.versions[option.current].caption;
                // The caption field may hold manual edits of the option in use, so those are revised too.
                var caption = isUsed && content.value.trim() !== '' ? content.value : shownCaption;
                var captionBox = optionsBox.querySelectorAll('.post-ai-caption')[optionIndex];
                var message = 'Revising option ' + (optionIndex + 1) + '…';

                if (isBusy) {
                    return;
                }

                if (revision.trim() === '') {
                    ai.showError(errorBox, 'Describe what should change in option ' + (optionIndex + 1) + ' first.');

                    return;
                }

                ai.showError(errorBox, '');
                setBusy(message);

                requestCaption(panel.dataset.reviseUrl, { caption: caption, revision: revision, brief: state.brief }, function (draft) {
                    if (draft !== '') {
                        captionBox.textContent = draft;
                        captionBox.scrollTop = captionBox.scrollHeight;
                        progress.update(message, Math.min(draft.length / caption.length, 0.95));
                    }
                })
                    .then(function (answer) {
                        option.versions.push({ caption: answer.caption, request: revision.trim() });
                        option.current = option.versions.length - 1;
                        setBusy('');

                        if (isUsed && content.value === caption) {
                            useOption(optionIndex);
                        } else {
                            render();
                        }
                    })
                    .catch(function (error) {
                        setBusy('');
                        captionBox.textContent = shownCaption;
                        ai.showError(errorBox, error.message);
                    });
            }

            function cardHeader(optionIndex, angle, note) {
                var header = element('div', 'd-flex align-items-start justify-content-between gap-2');
                var title = element('div', 'min-w-0');

                title.append(element('div', 'fw-semibold text-black', 'Option ' + (optionIndex + 1)), element('div', 'fs-12 text-muted', angle));
                header.append(title, element('span', 'fs-12 text-muted text-nowrap', note));

                return header;
            }

            function optionCard(option, optionIndex) {
                var version = option.versions[option.current];
                var isUsed = isShownVersionUsed(optionIndex);
                var column = element('div', 'col-lg-4');
                var card = element('div', 'post-ai-option' + (isUsed ? ' is-used' : ''));
                var actions = element('div', 'd-flex flex-wrap gap-2 mt-3');
                var useButton = actionButton(isUsed ? 'btn-success' : 'btn-outline-primary', isUsed ? 'In use' : 'Use this option', function () {
                    useOption(optionIndex);
                });
                var revision = ai.revision(
                    'postAiRevision' + optionIndex,
                    'What should change in option ' + (optionIndex + 1) + '?',
                    'Example: Lebih singkat, hapus emoji, sebutkan promonya di awal.',
                    Number(panel.dataset.maxRevisionLength),
                    function (text) {
                        reviseOption(optionIndex, text);
                    }
                );

                useButton.disabled = isUsed;
                card.append(cardHeader(optionIndex, option.angle, version.caption.length + ' characters'));

                if (option.versions.length > 1) {
                    card.append(ai.versionSwitcher(option, render));
                }

                if (version.request) {
                    card.append(element('div', 'fs-12 text-muted mt-2', 'Revision: ' + version.request));
                }

                actions.append(useButton, revision.button);
                card.append(element('div', 'post-ai-caption mt-3', version.caption), actions, revision.form);
                column.append(card);

                return column;
            }

            function renderUsed() {
                usedBox.classList.toggle('d-none', state.used === null);

                if (state.used === null) {
                    return;
                }

                var option = state.options[state.used.option];

                usedLabel.textContent = 'Using AI option ' + (state.used.option + 1)
                    + (option.versions.length > 1 ? ', version ' + (state.used.version + 1) : '')
                    + (content.value === option.versions[state.used.version].caption ? '.' : ', with your edits.');
                undoButton.classList.toggle('d-none', state.used.previousText === null);
            }

            function render() {
                optionsBox.replaceChildren.apply(optionsBox, state.options.map(optionCard));
                optionsBox.classList.toggle('d-none', state.options.length === 0);
                generateLabel.textContent = state.options.length === 0 ? 'Generate 3 options' : 'Generate 3 new options';
                renderUsed();
                storage.save(state);
            }

            // Shows the options while Claude writes them.
            function renderDrafts(drafts) {
                var writingIndex = drafts.findIndex(function (draft) {
                    return !draft.is_done;
                });
                var hasText = drafts[0].angle !== '';
                var fraction = drafts.reduce(function (sum, draft) {
                    return sum + (draft.is_done ? 1 : Math.min(draft.caption.length / USUAL_CAPTION_LENGTH, 0.9));
                }, 0) / drafts.length;

                optionsBox.replaceChildren.apply(optionsBox, drafts.map(function (draft, optionIndex) {
                    var isWriting = hasText && optionIndex === writingIndex;
                    var column = element('div', 'col-lg-4');
                    var card = element('div', 'post-ai-option' + (isWriting ? ' is-writing' : ''));

                    card.append(
                        cardHeader(optionIndex, draft.angle, draft.is_done ? 'Done' : (isWriting ? 'Writing…' : 'Waiting')),
                        element('div', 'post-ai-caption mt-3', draft.caption)
                    );
                    column.append(card);

                    return column;
                }));
                optionsBox.classList.remove('d-none');
                optionsBox.querySelectorAll('.post-ai-caption').forEach(function (box) {
                    box.scrollTop = box.scrollHeight;
                });

                if (writingIndex === -1) {
                    progress.update('Finishing…', 1);
                } else {
                    progress.update(hasText ? 'Writing option ' + (writingIndex + 1) + ' of ' + drafts.length + '…' : 'Thinking…', fraction);
                }
            }

            function generate() {
                if (isBusy) {
                    return;
                }

                if (brief.value.trim() === '') {
                    ai.showError(errorBox, 'Describe what the post is about first.');
                    brief.focus();

                    return;
                }

                var requestedBrief = brief.value;

                ai.showError(errorBox, '');
                setBusy('Thinking…');

                requestCaption(panel.dataset.generateUrl, { brief: requestedBrief }, renderDrafts)
                    .then(function (answer) {
                        state = {
                            brief: requestedBrief,
                            options: answer.options.map(function (option) {
                                return { angle: option.angle, versions: [{ caption: option.caption, request: null }], current: 0 };
                            }),
                            used: null
                        };
                        setBusy('');
                        render();
                    })
                    .catch(function (error) {
                        setBusy('');
                        render();
                        ai.showError(errorBox, error.message);
                    });
            }

            generateButton.addEventListener('click', generate);
            undoButton.addEventListener('click', undoUse);
            content.addEventListener('input', renderUsed);

            restore();
            render();
        })();
    </script>
@endpush
