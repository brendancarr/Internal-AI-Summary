(function () {
    function getConfig() {
        return window.internalAiSummary || {};
    }

    function getRenderedContent() {
        var selectors = getConfig().selectors || [];
        var bestNode = null;

        selectors.forEach(function (selector) {
            var node = document.querySelector(selector);

            if (!node) {
                return;
            }

            if (!bestNode || node.innerText.length > bestNode.innerText.length) {
                bestNode = node;
            }
        });

        return (bestNode || document.body).innerText.replace(/\s+/g, ' ').trim();
    }

    function setStatus(message, isError) {
        var status = document.getElementById('ias-summary-status');

        if (!status) {
            status = document.createElement('div');
            status.id = 'ias-summary-status';
            status.setAttribute('role', 'status');
            document.body.appendChild(status);
        }

        status.className = isError ? 'is-error' : 'is-success';
        status.textContent = message;

        window.setTimeout(function () {
            status.remove();
        }, 7000);
    }

    function requestSummary(options) {
        var config = getConfig();
        var body = new window.URLSearchParams();

        body.append('action', 'ias_generate_summary');
        body.append('nonce', config.adminNonce);
        body.append('post_id', config.postId);

        if (options.renderFromPost) {
            body.append('render_from_post', '1');
        } else {
            body.append('content', getRenderedContent());
        }

        return window.fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (response) {
                if (!response.success) {
                    var error = new Error(getErrorMessage(response.data));
                    error.debug = response.data && response.data.debug ? response.data.debug : null;
                    throw error;
                }

                return response.data;
            });
    }

    function getErrorMessage(data) {
        if (!data) {
            return 'The summary could not be generated.';
        }

        if (typeof data === 'string') {
            return data;
        }

        return data.message || 'The summary could not be generated.';
    }

    function showDebug(debug) {
        var debugNode = document.getElementById('ias-summary-debug');

        if (!debugNode) {
            return;
        }

        if (!debug) {
            debugNode.hidden = true;
            debugNode.textContent = '';
            return;
        }

        debugNode.hidden = false;
        debugNode.textContent = JSON.stringify(debug, null, 2);
    }

    function generateSummaryFromFrontend(event) {
        event.preventDefault();

        var adminBarButton = document.querySelector('#wp-admin-bar-ias-generate-summary > a');
        var originalLabel = adminBarButton ? adminBarButton.textContent : '';

        if (adminBarButton) {
            adminBarButton.textContent = 'Generating summary...';
        }

        requestSummary({ renderFromPost: false })
            .then(function () {
                setStatus('Summary saved. Refresh the page to see the updated text.', false);
            })
            .catch(function (error) {
                if (error.debug && window.console) {
                    window.console.error('Internal AI Summary debug', error.debug);
                }

                setStatus(error.message, true);
            })
            .finally(function () {
                if (adminBarButton) {
                    adminBarButton.textContent = originalLabel;
                }
            });
    }

    function generateSummaryFromEditor(event) {
        event.preventDefault();

        var button = event.currentTarget;
        var textarea = document.getElementById('ias_summary');
        var originalLabel = button.textContent;

        button.disabled = true;
        button.textContent = 'Generating...';
        showDebug(null);

        requestSummary({ renderFromPost: true })
            .then(function (data) {
                if (textarea && data.summary) {
                    textarea.value = data.summary;
                }

                setStatus('Summary saved.', false);
            })
            .catch(function (error) {
                showDebug(error.debug);
                setStatus(error.message, true);
            })
            .finally(function () {
                button.disabled = false;
                button.textContent = originalLabel;
            });
    }

    function renderSummary(summary, extraClass) {
        var aside = document.createElement('aside');
        var paragraph = document.createElement('p');

        aside.className = ('internal-ai-summary ' + (extraClass || '')).trim();
        aside.setAttribute('aria-label', 'Page summary');
        paragraph.textContent = summary;
        aside.appendChild(paragraph);

        return aside;
    }

    function generateShortcodeSummary(placeholder) {
        var config = window.internalAiSummaryShortcode || {};

        if (!config.ajaxUrl || !config.postId || !config.nonce) {
            return;
        }

        if (window.internalAiSummaryShortcodeRequest) {
            window.internalAiSummaryShortcodeRequest
                .then(function (summary) {
                    placeholder.replaceWith(renderSummary(summary, getPlaceholderExtraClass(placeholder)));
                })
                .catch(function () {
                    placeholder.remove();
                });
            return;
        }

        var body = new window.URLSearchParams();

        body.append('action', config.action);
        body.append('nonce', config.nonce);
        body.append('post_id', config.postId);

        placeholder.classList.add('is-loading');
        showShortcodeLoader(placeholder, config.loaderUrl);

        window.internalAiSummaryShortcodeRequest = window.fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (response) {
                if (!response.success || !response.data || !response.data.summary) {
                    throw new Error(getErrorMessage(response.data));
                }

                return response.data.summary;
            })
            .finally(function () {
                window.internalAiSummaryShortcodeRequest = null;
            });

        window.internalAiSummaryShortcodeRequest
            .then(function (summary) {
                placeholder.replaceWith(renderSummary(summary, getPlaceholderExtraClass(placeholder)));
            })
            .catch(function () {
                placeholder.remove();
            });
    }

    function showShortcodeLoader(placeholder, loaderUrl) {
        if (!loaderUrl) {
            return;
        }

        var image = document.createElement('img');

        placeholder.textContent = '';
        image.src = loaderUrl;
        image.alt = 'Loading summary';
        image.className = 'internal-ai-summary-loader';
        placeholder.appendChild(image);
    }

    function getPlaceholderExtraClass(placeholder) {
        return Array.prototype.filter.call(placeholder.classList, function (className) {
            return className !== 'internal-ai-summary-placeholder' && className !== 'is-loading';
        }).join(' ');
    }

    document.addEventListener('DOMContentLoaded', function () {
        var adminBarButton = document.querySelector('#wp-admin-bar-ias-generate-summary > a');
        var editorButton = document.getElementById('ias-generate-summary-button');
        var placeholders = document.querySelectorAll('[data-ias-summary-placeholder]');

        if (adminBarButton) {
            adminBarButton.addEventListener('click', generateSummaryFromFrontend);
        }

        if (editorButton) {
            editorButton.addEventListener('click', generateSummaryFromEditor);
        }

        placeholders.forEach(generateShortcodeSummary);
    });
}());
