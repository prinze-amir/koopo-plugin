(function () {
    'use strict';

    function parseConfig(root) {
        try {
            return JSON.parse(root.getAttribute('data-config') || '{}');
        } catch (error) {
            return {};
        }
    }

    function parsePayload(input) {
        try {
            var value = JSON.parse(input.value || '[]');
            return Array.isArray(value) ? value : [];
        } catch (error) {
            return [];
        }
    }

    function escapeHtml(value) {
        return String(value || '').replace(/[&<>"']/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    function request(config, path, body) {
        return fetch(String(config.root || '') + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': String(config.nonce || '')
            },
            body: JSON.stringify(body || {})
        }).then(function (response) {
            return response.json().then(function (payload) {
                if (!response.ok) {
                    throw new Error(payload && payload.message ? payload.message : 'Request failed.');
                }
                return payload;
            });
        });
    }

    function updatePayload(payloadInput, videos) {
        payloadInput.value = JSON.stringify(videos);
        payloadInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function captureThumbnail(file, onThumbnail) {
        var video = document.createElement('video');
        var url = URL.createObjectURL(file);
        var timeout;

        function cleanup() {
            clearTimeout(timeout);
            video.onloadeddata = video.onerror = null;
            video.removeAttribute('src');
            video.load();
            URL.revokeObjectURL(url);
        }

        video.preload = 'auto';
        video.muted = true;
        video.playsInline = true;
        video.onerror = cleanup;
        video.onloadeddata = function () {
            try {
                if (!video.videoWidth || !video.videoHeight) {
                    return;
                }
                var canvas = document.createElement('canvas');
                var scale = Math.min(1, 320 / Math.max(video.videoWidth, video.videoHeight));
                canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
                canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                onThumbnail(canvas.toDataURL('image/jpeg', 0.8));
            } finally {
                cleanup();
            }
        };
        timeout = setTimeout(cleanup, 5000);
        video.src = url;
    }

    function renderList(root, config, videos, thumbnails, pending) {
        var list = root.querySelector('[data-koopo-gd-bunny-list]');
        var payloadInput = root.querySelector('[data-koopo-gd-bunny-payload]');
        if (!list || !payloadInput) {
            return;
        }

        if (payloadInput.value !== JSON.stringify(videos)) {
            updatePayload(payloadInput, videos);
        }

        if (!videos.length && !pending) {
            list.innerHTML = '';
            return;
        }

        list.innerHTML = (pending ? videos.concat(pending) : videos).map(function (video) {
            var id = String(video.provider_video_id || '');
            var title = String(video.title || 'Uploaded video');
            var status = String(video.status || 'processing');
            var isPending = video === pending;
            var thumbnail = isPending ? pending.thumbnail : thumbnails.get(id) || video.poster_url;
            var preview = thumbnail ? '<img class="koopo-gd-bunny-field__thumbnail" src="' + escapeHtml(thumbnail) + '" alt="">' : '';
            return '' +
                '<article class="koopo-gd-bunny-field__item" data-provider-video-id="' + escapeHtml(id) + '">' +
                preview +
                '  <div class="koopo-gd-bunny-field__item-copy">' +
                '    <strong>' + escapeHtml(title) + '</strong>' +
                '    <span>' + escapeHtml(status) + '</span>' +
                '  </div>' +
                (isPending ? '' : '  <button type="button" class="button-link-delete" data-koopo-gd-bunny-remove="' + escapeHtml(id) + '">' + escapeHtml((config.text && config.text.remove) || 'Remove') + '</button>') +
                '</article>';
        }).join('');
    }

    function setStatus(root, message) {
        var status = root.querySelector('[data-koopo-gd-bunny-status]');
        if (status) {
            status.textContent = message || '';
        }
    }

    function setProgress(root, value) {
        var wrap = root.querySelector('[data-koopo-gd-bunny-progress]');
        var bar = root.querySelector('[data-koopo-gd-bunny-progress-bar]');
        if (!wrap || !bar) {
            return;
        }

        if (value === null || value === undefined) {
            wrap.hidden = true;
            bar.style.width = '0%';
            return;
        }

        wrap.hidden = false;
        bar.style.width = String(Math.max(0, Math.min(100, value))) + '%';
    }

    function initUploader(root) {
        var config = parseConfig(root);
        var input = root.querySelector('[data-koopo-gd-bunny-file]');
        var pick = root.querySelector('[data-koopo-gd-bunny-pick]');
        var payloadInput = root.querySelector('[data-koopo-gd-bunny-payload]');
        var videos = payloadInput ? parsePayload(payloadInput) : [];
        var busy = false;
        var thumbnails = new Map();
        var rights = root.querySelector('[data-koopo-gd-bunny-rights]');
        var form = root.closest('form');
        if (form) form.addEventListener('submit', function (event) {
            if (busy) { event.preventDefault(); event.stopImmediatePropagation(); setStatus(root, 'Please wait for your video upload to finish.'); }
        }, true);

        renderList(root, config, videos, thumbnails);

        if (!input || !pick || !payloadInput) {
            return;
        }

        pick.addEventListener('click', function () {
            input.click();
        });

        input.addEventListener('change', function () {
            var file = input.files && input.files[0] ? input.files[0] : null;
            if (!file) {
                return;
            }

            if (!window.tus || !window.tus.Upload) {
                setStatus(root, 'Upload library is unavailable.');
                return;
            }

            if (!rights || !rights.checked) {
                setStatus(root, 'Confirm that you have permission to upload this video.');
                input.value = '';
                return;
            }
            busy = true;
            pick.disabled = true;
            setStatus(root, (config.text && config.text.uploading) || 'Uploading...');
            setProgress(root, 0);
            var pending = { title: file.name, status: (config.text && config.text.uploading) || 'Uploading...' };
            var uploadedId = '';
            renderList(root, config, videos, thumbnails, pending);
            if (document.createElement && typeof URL !== 'undefined' && URL.createObjectURL) {
                captureThumbnail(file, function (thumbnail) {
                    if (pending) {
                        pending.thumbnail = thumbnail;
                        renderList(root, config, videos, thumbnails, pending);
                    } else if (uploadedId && videos.some(function (video) {
                        return String(video.provider_video_id) === uploadedId;
                    })) {
                        thumbnails.set(uploadedId, thumbnail);
                        renderList(root, config, videos, thumbnails);
                    }
                });
            }

            request(config, '/init', {
                post_id: Number(config.postId || 0),
                post_type: config.postType,
                rights_confirmation: rights.checked,
                name: file.name,
                mime: file.type || '',
                size: file.size || 0
            }).then(function (init) {
                if (!init || !init.upload || !init.upload.url || !init.upload.headers) {
                    throw new Error('Upload could not be initialized.');
                }

                return new Promise(function (resolve, reject) {
                    var upload = new window.tus.Upload(file, {
                        endpoint: init.upload.url,
                        headers: init.upload.headers,
                        retryDelays: [0, 1000, 3000, 5000],
                        chunkSize: 5 * 1024 * 1024,
                        metadata: {
                            filename: file.name,
                            filetype: file.type || 'video/mp4'
                        },
                        onError: reject,
                        onProgress: function (uploaded, total) {
                            if (total > 0) {
                                setProgress(root, Math.round((uploaded / total) * 100));
                            }
                        },
                        onSuccess: function () {
                            resolve(init);
                        }
                    });
                    upload.start();
                });
            }).then(function (init) {
                setStatus(root, (config.text && config.text.processing) || 'Processing');
                pending.status = (config.text && config.text.processing) || 'Processing';
                renderList(root, config, videos, thumbnails, pending);
                return request(config, '/complete', {
                    post_id: Number(config.postId || 0),
                    post_type: config.postType,
                    video_id: init.video_id,
                    session_token: init.session_token,
                    title: file.name
                });
            }).then(function (item) {
                videos = videos.filter(function (video) {
                    return String(video.provider_video_id || '') !== String(item.provider_video_id || '');
                });
                uploadedId = String(item.provider_video_id || '');
                if (uploadedId && pending.thumbnail) {
                    thumbnails.set(uploadedId, pending.thumbnail);
                }
                pending = null;
                videos.push(item);
                renderList(root, config, videos, thumbnails);
                setStatus(root, (config.text && config.text.processing) || 'Processing');
            }).catch(function (error) {
                pending = null;
                renderList(root, config, videos, thumbnails);
                setStatus(root, error && error.message ? error.message : ((config.text && config.text.failed) || 'Upload failed.'));
            }).then(function () {
                busy = false;
                pick.disabled = false;
                input.value = '';
                setProgress(root, null);
            });
        });

        root.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-koopo-gd-bunny-remove]');
            if (!remove) {
                return;
            }

            event.preventDefault();
            if (busy) return;
            var previousVideos = videos.slice();
            var providerVideoId = String(remove.getAttribute('data-koopo-gd-bunny-remove') || '');
            videos = videos.filter(function (video) {
                return String(video.provider_video_id || '') !== providerVideoId;
            });
            renderList(root, config, videos, thumbnails);

            if (Number(config.postId || 0) > 0 && providerVideoId) {
                busy = true;
                pick.disabled = true;
                request(config, '/remove', {
                    post_id: Number(config.postId || 0),
                    post_type: config.postType,
                    provider_video_id: providerVideoId
                }).catch(function (error) {
                    videos = previousVideos;
                    renderList(root, config, videos, thumbnails);
                    setStatus(root, error.message || 'Removal failed. Please try again.');
                }).then(function () { busy = false; pick.disabled = false; });
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-koopo-gd-bunny-video]').forEach(initUploader);
    });
}());
