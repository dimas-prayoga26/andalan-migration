{{-- Images designed by Claude. The fields have no name; only the JPEG files added to the file input are submitted with the post. --}}
<div
    class="post-ai-panel d-none"
    id="postImagePanel"
    data-generate-url="{{ route('cms.social-media-posts.images.store') }}"
    data-revise-url="{{ route('cms.social-media-posts.images.revise') }}"
    data-restore="{{ session()->hasOldInput() ? '1' : '0' }}"
    data-max-revision-length="{{ \App\Http\Requests\Cms\SocialMediaCaptionRevisionRequest::MAX_REVISION_LENGTH }}"
    data-max-files="{{ $maxMediaFiles }}"
    data-formats="{{ json_encode(\App\Services\Claude\ImageDesigner::FORMATS) }}"
    data-styles="{{ json_encode(\App\Services\Claude\ImageDesigner::STYLES) }}"
>
    @include('cms.social-media-posts.partials.ai-notice')

    <div class="row g-3">
        <div class="col-lg-9">
            <label class="form-label" for="postImageBrief">What is the image about?</label>
            <textarea
                id="postImageBrief"
                class="form-control"
                rows="3"
                maxlength="{{ \App\Http\Requests\Cms\SocialMediaImageRequest::MAX_BRIEF_LENGTH }}"
                placeholder="Example: Promo karpet masjid diskon 20% sampai 31 Desember, warna hijau dan krem, kesan tenang."
            ></textarea>
        </div>
        <div class="col-lg-3">
            <label class="form-label" for="postImageFormat">Size</label>
            <select id="postImageFormat" class="form-control">
                @foreach (\App\Services\Claude\ImageDesigner::FORMATS as $formatValue => $format)
                    <option value="{{ $formatValue }}" @selected($formatValue === 'portrait')>{{ $format['label'] }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="form-text">Claude designs posters, illustrations and infographics, not photos. The caption is taken into account too.</div>

    <button type="button" class="btn btn-primary btn-sm mt-3" id="postImageGenerate" @disabled(! $isAiConfigured)>
        <i class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></i><span id="postImageGenerateLabel">Generate 3 images</span>
    </button>
    @include('cms.social-media-posts.partials.ai-progress', ['id' => 'postImageProgress'])
    <div class="text-danger fs-13 mt-2 d-none" id="postImageError" role="alert"></div>

    <fieldset class="row g-3 mt-1 d-none" id="postImageOptions"></fieldset>
</div>

@push('scripts')
    <script>
        (function () {
            var ai = window.postAi;
            var element = ai.element;
            var actionButton = ai.actionButton;
            var panel = document.getElementById('postImagePanel');
            var brief = document.getElementById('postImageBrief');
            var formatSelect = document.getElementById('postImageFormat');
            var generateButton = document.getElementById('postImageGenerate');
            var generateLabel = document.getElementById('postImageGenerateLabel');
            var errorBox = document.getElementById('postImageError');
            var optionsBox = document.getElementById('postImageOptions');
            var addedBox = document.getElementById('postImageAdded');
            var mediaInput = document.getElementById('postMedia');
            var progress = ai.progress('postImageProgress');
            var storage = ai.storage('cms-post-ai-images', panel.dataset.restore === '1');
            var formats = JSON.parse(panel.dataset.formats);
            var styles = JSON.parse(panel.dataset.styles);
            var maxFiles = Number(panel.dataset.maxFiles);
            var isConfigured = !generateButton.disabled;
            var isBusy = false;
            // Files the user picked themselves. The images made here are added after them.
            var pickedFiles = Array.from(mediaInput.files);
            var imageFiles = {};
            // A design is about this long, which is only used to fill the progress bar.
            var USUAL_SVG_LENGTH = 2000;

            // options: [{ id, style, format, versions: [{ svg, request }], current }], added: [{ id, version, svg, format }]
            var state = { brief: '', options: [], added: [] };

            var setPanelOpen = ai.connectPanel(document.getElementById('postImageToggle'), panel, function () {
                if (brief.value === '') {
                    brief.value = document.getElementById('postAiBrief').value;
                }

                brief.focus();
            });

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

            function svgUrl(svg) {
                return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
            }

            // The HTML parser closes the elements Claude has not finished, so the image can be shown while it is drawn.
            function unfinishedSvgUrl(svg) {
                var root = new DOMParser().parseFromString(svg, 'text/html').querySelector('svg');

                return root ? svgUrl(new XMLSerializer().serializeToString(root)) : null;
            }

            // Instagram accepts JPEG only.
            function createJpeg(image) {
                return new Promise(function (resolve, reject) {
                    var size = formats[image.format];
                    var picture = new Image();

                    picture.onload = function () {
                        var canvas = document.createElement('canvas');
                        var context = canvas.getContext('2d');

                        canvas.width = size.width;
                        canvas.height = size.height;
                        context.fillStyle = '#fff';
                        context.fillRect(0, 0, size.width, size.height);
                        context.drawImage(picture, 0, 0, size.width, size.height);
                        canvas.toBlob(function (blob) {
                            if (blob) {
                                resolve(new File([blob], 'ai-' + image.id + '-v' + (image.version + 1) + '.jpg', { type: 'image/jpeg' }));
                            } else {
                                reject(new Error('The image could not be turned into a file. Try again.'));
                            }
                        }, 'image/jpeg', 0.95);
                    };
                    picture.onerror = function () {
                        reject(new Error('The image could not be shown. Generate it again.'));
                    };
                    picture.src = svgUrl(image.svg);
                });
            }

            function fileKey(image) {
                return image.id + ':' + image.version;
            }

            function syncFiles() {
                var transfer = new DataTransfer();

                pickedFiles.forEach(function (file) {
                    transfer.items.add(file);
                });
                state.added.forEach(function (image) {
                    transfer.items.add(imageFiles[fileKey(image)]);
                });
                mediaInput.files = transfer.files;
            }

            function addImage(image) {
                return createJpeg(image).then(function (file) {
                    var existingIndex = state.added.findIndex(function (added) {
                        return added.id === image.id;
                    });

                    if (existingIndex === -1 && pickedFiles.length + state.added.length >= maxFiles) {
                        throw new Error('A post can have up to ' + maxFiles + ' files. Remove one first.');
                    }

                    imageFiles[fileKey(image)] = file;

                    if (existingIndex === -1) {
                        state.added.push(image);
                    } else {
                        state.added[existingIndex] = image;
                    }
                });
            }

            function removeImage(id) {
                state.added = state.added.filter(function (added) {
                    return added.id !== id;
                });
                renderOptions();
            }

            function isAdded(option) {
                return state.added.some(function (added) {
                    return added.id === option.id && added.version === option.current;
                });
            }

            function useOption(option) {
                ai.showError(errorBox, '');
                addImage({ id: option.id, version: option.current, svg: option.versions[option.current].svg, format: option.format })
                    .then(renderOptions)
                    .catch(function (error) {
                        renderOptions();
                        ai.showError(errorBox, error.message);
                    });
            }

            function preview(format, url, alt) {
                var frame = element('div', 'post-ai-image mt-3');

                frame.style.aspectRatio = formats[format].width + ' / ' + formats[format].height;

                if (url) {
                    var picture = element('img');

                    picture.src = url;
                    picture.alt = alt;
                    frame.append(picture);
                }

                return frame;
            }

            // Replaces the picture only once the new one can be shown, so the drawing does not flicker.
            function showDraft(frame, svg) {
                var url = unfinishedSvgUrl(svg);
                var picture = element('img');

                if (!url) {
                    return;
                }

                picture.alt = '';
                picture.onload = function () {
                    if (isBusy) {
                        frame.replaceChildren(picture);
                    }
                };
                picture.src = url;
            }

            function cardHeader(optionIndex, style, note) {
                var header = element('div', 'd-flex align-items-start justify-content-between gap-2');
                var title = element('div', 'min-w-0');

                title.append(element('div', 'fw-semibold text-black', 'Image ' + (optionIndex + 1)), element('div', 'fs-12 text-muted', styles[style].label));
                header.append(title, element('span', 'fs-12 text-muted text-nowrap', note));

                return header;
            }

            function reviseOption(option, optionIndex, text) {
                var current = option.versions[option.current].svg;
                var wasAdded = isAdded(option);
                var frame = optionsBox.querySelectorAll('.post-ai-image')[optionIndex];
                var message = 'Revising image ' + (optionIndex + 1) + '…';
                var body = new FormData();

                if (isBusy) {
                    return;
                }

                if (text.trim() === '') {
                    ai.showError(errorBox, 'Describe what should change in image ' + (optionIndex + 1) + ' first.');

                    return;
                }

                body.append('svg', current);
                body.append('revision', text);
                body.append('brief', state.brief);
                body.append('format', option.format);
                ai.showError(errorBox, '');
                setBusy(message);

                ai.request(panel.dataset.reviseUrl, body, function (draft) {
                    progress.update(message, Math.min(draft.length / current.length, 0.95));
                    showDraft(frame, draft);
                })
                    .then(function (answer) {
                        option.versions.push({ svg: answer.svg, request: text.trim() });
                        option.current = option.versions.length - 1;
                        setBusy('');

                        if (wasAdded) {
                            useOption(option);
                        } else {
                            renderOptions();
                        }
                    })
                    .catch(function (error) {
                        setBusy('');
                        frame.replaceWith(preview(option.format, svgUrl(current), 'Image ' + (optionIndex + 1)));
                        ai.showError(errorBox, error.message);
                    });
            }

            function optionCard(option, optionIndex) {
                var version = option.versions[option.current];
                var added = isAdded(option);
                var column = element('div', 'col-md-6 col-lg-4');
                var card = element('div', 'post-ai-option' + (added ? ' is-used' : ''));
                var actions = element('div', 'd-flex flex-wrap gap-2 mt-3');
                var addButton = actionButton(added ? 'btn-success' : 'btn-outline-primary', added ? 'Added to post' : 'Add to post', function () {
                    addButton.disabled = true;
                    addButton.textContent = 'Adding…';
                    useOption(option);
                });
                var revision = ai.revision(
                    'postImageRevision' + optionIndex,
                    'What should change in image ' + (optionIndex + 1) + '?',
                    'Example: Latar biru tua, judul lebih besar, hapus ikon di kanan.',
                    Number(panel.dataset.maxRevisionLength),
                    function (text) {
                        reviseOption(option, optionIndex, text);
                    }
                );

                addButton.disabled = added;
                card.append(cardHeader(optionIndex, option.style, formats[option.format].width + ' × ' + formats[option.format].height));

                if (option.versions.length > 1) {
                    card.append(ai.versionSwitcher(option, renderOptions));
                }

                if (version.request) {
                    card.append(element('div', 'fs-12 text-muted mt-2', 'Revision: ' + version.request));
                }

                actions.append(addButton, revision.button);
                card.append(preview(option.format, svgUrl(version.svg), 'Image ' + (optionIndex + 1) + ', ' + styles[option.style].label), actions, revision.form);
                column.append(card);

                return column;
            }

            function renderAdded() {
                addedBox.replaceChildren.apply(addedBox, state.added.map(function (image) {
                    var item = element('div', 'post-ai-added');
                    var picture = element('img');

                    picture.src = svgUrl(image.svg);
                    picture.alt = 'AI image added to the post';
                    item.append(picture, actionButton('btn-link text-danger p-0', 'Remove', function () {
                        removeImage(image.id);
                    }));

                    return item;
                }));
                addedBox.classList.toggle('d-none', state.added.length === 0);
                syncFiles();
            }

            function renderOptions() {
                renderAdded();
                storage.save(state);

                // Removing an added image while new ones are drawn must not wipe the drawings.
                if (isBusy) {
                    return;
                }

                optionsBox.replaceChildren.apply(optionsBox, state.options.map(optionCard));
                optionsBox.classList.toggle('d-none', state.options.length === 0);
                generateLabel.textContent = state.options.length === 0 ? 'Generate 3 images' : 'Generate 3 new images';
            }

            // Each style is its own request, so the three images are drawn at the same time.
            function generate() {
                var styleKeys = Object.keys(styles);
                var format = formatSelect.value;
                var requestedBrief = brief.value;
                var generationId = Date.now().toString(36);
                var drawnParts = [];
                var notes = [];
                var frames = [];
                var doneCount = 0;

                if (isBusy) {
                    return;
                }

                if (requestedBrief.trim() === '') {
                    ai.showError(errorBox, 'Describe what the image is about first.');
                    brief.focus();

                    return;
                }

                function updateProgress() {
                    var sum = drawnParts.reduce(function (total, part) {
                        return total + part;
                    }, 0);

                    progress.update(sum > 0 ? 'Drawing 3 images, ' + doneCount + ' done…' : 'Thinking…', sum / styleKeys.length);
                }

                ai.showError(errorBox, '');
                setBusy('Thinking…');

                optionsBox.replaceChildren.apply(optionsBox, styleKeys.map(function (style, optionIndex) {
                    var column = element('div', 'col-md-6 col-lg-4');
                    var card = element('div', 'post-ai-option is-writing');
                    var header = cardHeader(optionIndex, style, 'Thinking…');

                    drawnParts.push(0);
                    notes.push(header.lastChild);
                    frames.push(preview(format, null, ''));
                    card.append(header, frames[optionIndex]);
                    column.append(card);

                    return column;
                }));
                optionsBox.classList.remove('d-none');

                Promise.allSettled(styleKeys.map(function (style, optionIndex) {
                    var body = new FormData();

                    body.append('brief', requestedBrief);
                    body.append('caption', document.getElementById('postContent').value);
                    body.append('format', format);
                    body.append('style', style);

                    return ai.request(panel.dataset.generateUrl, body, function (draft) {
                        drawnParts[optionIndex] = Math.min(draft.length / USUAL_SVG_LENGTH, 0.95);
                        notes[optionIndex].textContent = draft === '' ? 'Thinking…' : 'Drawing…';
                        showDraft(frames[optionIndex], draft);
                        updateProgress();
                    }).then(function (answer) {
                        drawnParts[optionIndex] = 1;
                        doneCount += 1;
                        notes[optionIndex].textContent = 'Done';
                        updateProgress();

                        return { id: generationId + optionIndex, style: style, format: format, versions: [{ svg: answer.svg, request: null }], current: 0 };
                    }, function (error) {
                        notes[optionIndex].textContent = 'Failed';

                        throw error;
                    });
                })).then(function (results) {
                    var finished = results.filter(function (result) {
                        return result.status === 'fulfilled';
                    });
                    var failed = results.filter(function (result) {
                        return result.status === 'rejected';
                    });

                    setBusy('');

                    if (finished.length > 0) {
                        state.brief = requestedBrief;
                        state.options = finished.map(function (result) {
                            return result.value;
                        });
                    }

                    renderOptions();

                    if (failed.length > 0) {
                        ai.showError(errorBox, failed.length + ' of ' + results.length + ' images failed. ' + failed[0].reason.message);
                    }
                });
            }

            function restore() {
                var stored = storage.restore();

                if (!stored || !Array.isArray(stored.options)) {
                    renderOptions();

                    return;
                }

                state = { brief: stored.brief, options: stored.options, added: [] };
                brief.value = state.brief || '';
                setPanelOpen(brief.value !== '' || state.options.length > 0);
                Promise.allSettled(stored.added.map(addImage)).then(renderOptions);
            }

            mediaInput.addEventListener('change', function () {
                pickedFiles = Array.from(mediaInput.files);
                syncFiles();
            });
            generateButton.addEventListener('click', generate);

            restore();
        })();
    </script>
@endpush
