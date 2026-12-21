/**
 * Site chrome + home-page interactions.
 * Depends on jQuery (provided by Omeka core). Masonry + imagesLoaded are loaded
 * for pages that use the "Selected items" grid; all blocks below are guarded so
 * the script is safe to load on every page.
 */
(function ($) {
    'use strict';

    $(function () {
        setupOverlays();
        setupMasonry();
        setupCopyEmail();
        setupItemDetails();
        setupViewSwitcher();
        setupLightbox();
        setupSearchFilters();
        setupSectionLoadMore();
        setupRevealMore();
    });

    /* ------------------------------------------------------------------ *
     * Search panel
     * ------------------------------------------------------------------ */
    function setupOverlays() {
        var $searchPanel = $('#search-panel');
        var $searchTrigger = $('#search-trigger');

        function open() {
            $searchPanel.addClass('active').attr('aria-hidden', 'false');
            $searchTrigger.attr('aria-expanded', 'true');
        }
        function close() {
            $searchPanel.removeClass('active').attr('aria-hidden', 'true');
            $searchTrigger.attr('aria-expanded', 'false');
        }

        $searchTrigger.on('click keydown', function (e) {
            if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') {
                return;
            }
            e.preventDefault();
            open();
            $('#panel-search-input').trigger('focus');
        });

        $('.close-search-panel').on('click', close);

        // Other openers (the results page's "חיפוש חדש"): open the panel
        // carrying the opener's form state - its search term and the content
        // types currently ticked in it.
        $('.open-search-panel').on('click', function (e) {
            e.preventDefault();
            var $source = $(this).closest('form');
            var $panelForm = $searchPanel.find('form');
            if ($source.length && $panelForm.length) {
                $panelForm.find('input[name="q"]').val($source.find('input[name="q"]').val() || '');
                // A list page's drawer carries its one type as a hidden input.
                var types = $source.find('input[name="types[]"]:checked, input[type="hidden"][name="types[]"]').map(function () {
                    return this.value;
                }).get();
                $panelForm.find('input[name="types[]"]').each(function () {
                    this.checked = types.indexOf(this.value) !== -1;
                });
            }
            open();
            $('#panel-search-input').trigger('focus');
        });

        // A click anywhere outside the open panel closes it. Clicks on a
        // trigger are left alone, since that same click is what opened it.
        $(document).on('click', function (e) {
            if (!$searchPanel.hasClass('active')) {
                return;
            }
            if ($(e.target).closest('#search-panel, #search-trigger, .open-search-panel').length) {
                return;
            }
            close();
        });

        $(document).on('keyup', function (e) {
            if (e.key === 'Escape') {
                close();
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * "Selected items" masonry grid + load more
     * ------------------------------------------------------------------ */
    function setupMasonry() {
        var grid = document.querySelector('.masonry-grid');
        if (!grid || typeof Masonry === 'undefined') {
            return;
        }
        var src = grid.getAttribute('data-src');
        if (!src) {
            initMasonryGrid(grid);
            return;
        }
        // Tiles are fetched separately; the section stays hidden until they arrive.
        fetch(src, { credentials: 'same-origin' })
            .then(function (response) {
                return response.ok ? response.text() : '';
            })
            .then(function (html) {
                if (!html.trim()) {
                    return;
                }
                grid.insertAdjacentHTML('beforeend', html);
                revealSelectedItems();
                initMasonryGrid(grid);
            })
            .catch(function () {
                /* leave the section hidden */
            });
    }

    function revealSelectedItems() {
        ['selected-items-divider', 'selected-items-section'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) {
                el.removeAttribute('hidden');
            }
        });
    }

    function initMasonryGrid(grid) {
        var batchSize = parseInt(grid.getAttribute('data-batch'), 10) || 8;
        var initial = parseInt(grid.getAttribute('data-initial'), 10) || batchSize;

        // Detach every item beyond the initial batch; reveal them on demand.
        var pending = Array.prototype.slice.call(grid.querySelectorAll('.grid-item'));
        pending = pending.slice(initial);
        pending.forEach(function (item) {
            item.parentNode.removeChild(item);
        });

        var msnry;
        function initMasonry() {
            msnry = new Masonry(grid, {
                itemSelector: '.grid-item',
                columnWidth: '.grid-sizer',
                percentPosition: true,
                originLeft: false // RTL
            });
        }

        if (typeof imagesLoaded !== 'undefined') {
            imagesLoaded(grid, initMasonry);
        } else {
            initMasonry();
        }

        var $button = $('#load-more');
        if (!pending.length) {
            $button.closest('.load-more-container').hide();
            return;
        }
        $button.closest('.load-more-container').removeAttr('hidden').show();

        $button.on('click', function () {
            var batch = pending.splice(0, batchSize);
            batch.forEach(function (item) {
                grid.appendChild(item);
            });
            if (msnry && typeof imagesLoaded !== 'undefined') {
                imagesLoaded(grid, function () {
                    msnry.appended(batch);
                    msnry.layout();
                });
            } else if (msnry) {
                msnry.appended(batch);
                msnry.layout();
            }
            if (!pending.length) {
                $button.closest('.load-more-container').hide();
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * Item page: "show more" details drawer (Person/Org hero)
     * ------------------------------------------------------------------ */
    function setupItemDetails() {
        var $toggle = $('#toggle-item-details');
        var $drawer = $('#item-details-drawer');
        if (!$toggle.length || !$drawer.length) {
            return;
        }
        $toggle.on('click', function () {
            var open = $drawer.toggleClass('details-closed').hasClass('details-closed') === false;
            $drawer.toggleClass('details-opened', open);
            $toggle.attr('aria-expanded', open ? 'true' : 'false');
            $toggle.text(open ? 'להציג פחות –' : 'להציג עוד +');
        });
    }

    /* ------------------------------------------------------------------ *
     * Item page: grid / list view switcher for related items
     * ------------------------------------------------------------------ */
    function setupViewSwitcher() {
        var $container = $('#results-container');
        if (!$container.length) {
            return;
        }
        var $grid = $('#grid-view-btn');
        var $list = $('#list-view-btn');

        $grid.on('click', function () {
            $container.addClass('is-grid').removeClass('is-list');
            $grid.addClass('active');
            $list.removeClass('active');
        });
        $list.on('click', function () {
            $container.addClass('is-list').removeClass('is-grid');
            $list.addClass('active');
            $grid.removeClass('active');
        });
    }

    /* ------------------------------------------------------------------ *
     * Item page: installation-photos lightbox (images + YouTube videos)
     * ------------------------------------------------------------------ */
    function setupLightbox() {
        var $overlay = $('#image-lightbox');
        var $thumbs = $('.gallery-thumb-btn');
        if (!$overlay.length || !$thumbs.length) {
            return;
        }

        var $image = $('#lightbox-image');
        var $video = $('#lightbox-video');
        var $caption = $('#lightbox-caption');
        var $download = $overlay.find('.lightbox-download');
        var items = $thumbs.toArray();
        var current = 0;

        function render() {
            var el = items[current];
            var kind = el.getAttribute('data-lightbox-kind');
            var src = el.getAttribute('data-lightbox-src') || '';
            var caption = el.getAttribute('data-lightbox-caption') || '';

            $caption.text(caption);
            if (kind === 'video') {
                $image.attr('src', '').hide();
                $video.html('<iframe src="' + src + '" title="' + caption +
                    '" frameborder="0" allow="accelerometer; autoplay; encrypted-media; picture-in-picture" allowfullscreen></iframe>');
                $video.prop('hidden', false).show();
                $download.hide();
            } else {
                $video.html('').prop('hidden', true).hide();
                $image.attr('src', src).attr('alt', caption).show();
                $download.attr('data-href', el.getAttribute('data-lightbox-download') || src).show();
            }
        }

        function open(index) {
            current = index;
            render();
            $overlay.addClass('active').attr('aria-hidden', 'false');
        }
        function close() {
            $overlay.removeClass('active').attr('aria-hidden', 'true');
            $video.html('').prop('hidden', true); // stop video playback
            $image.attr('src', '');
        }
        function step(delta) {
            current = (current + delta + items.length) % items.length;
            render();
        }

        $thumbs.each(function (i, el) {
            $(el).on('click', function () { open(i); });
        });
        $overlay.find('.lightbox-close').on('click', close);
        $overlay.find('.lightbox-prev').on('click', function () { step(-1); });
        $overlay.find('.lightbox-next').on('click', function () { step(1); });
        $download.on('click', function () {
            var href = $(this).attr('data-href');
            if (href) {
                window.open(href, '_blank', 'noopener');
            }
        });
        $overlay.on('click', function (e) {
            if (e.target === this) {
                close();
            }
        });
        $(document).on('keyup', function (e) {
            if (!$overlay.hasClass('active')) {
                return;
            }
            if (e.key === 'Escape') { close(); }
            else if (e.key === 'ArrowRight') { step(1); }
            else if (e.key === 'ArrowLeft') { step(-1); }
        });
    }

    /* ------------------------------------------------------------------ *
     * Search results: filter drawer toggle + domain/event-type column gating
     * ------------------------------------------------------------------ */
    function setupSearchFilters() {
        var $drawer = $('#filter-drawer');
        if (!$drawer.length) {
            return;
        }

        // Open / close the filter drawer.
        var $toggle = $('#toggle-filters');
        $toggle.on('click', function () {
            var open = !$drawer.hasClass('drawer-open');
            $drawer.toggleClass('drawer-open', open).toggleClass('drawer-closed', !open);
            $toggle.attr('aria-expanded', open ? 'true' : 'false');
            $toggle.find('i')
                .toggleClass('ph-caret-up', open)
                .toggleClass('ph-caret-down', !open);
        });

        // Search mode: the domain (תחום) column applies only when Events (16)
        // or Documents (15) are among the selected item types. A list page
        // (one type) has no type column and no gating.
        var $typeInputs = $drawer.find('.filter-col-types input[type="checkbox"]');
        if (!$typeInputs.length) {
            return;
        }
        var $depCols = $drawer.find('.filter-col-domains');
        function refreshDependentColumns() {
            var enabled = false;
            $typeInputs.each(function () {
                var v = parseInt(this.value, 10);
                if (this.checked && (v === 15 || v === 16)) {
                    enabled = true;
                }
            });
            $depCols.toggleClass('col-disabled', !enabled);
            $depCols.find('input[type="checkbox"]').prop('disabled', !enabled);
        }
        $typeInputs.on('change', refreshDependentColumns);
        refreshDependentColumns();
    }

    /* ------------------------------------------------------------------ *
     * Search results: per-section "load more". Each button fetches the
     * section's next batch (?section=<tpl>&offset=N, rendered by
     * browse.phtml) and appends the cards to its section.
     * ------------------------------------------------------------------ */
    function setupSectionLoadMore() {
        $('.section-load-more').on('click', function () {
            var $btn = $(this);
            var offset = parseInt($btn.attr('data-offset'), 10) || 0;
            var total = parseInt($btn.attr('data-total'), 10) || 0;
            var $content = $btn.closest('.search-section').find('.group-content');
            if ($btn.prop('disabled')) {
                return;
            }
            $btn.prop('disabled', true);
            fetch($btn.attr('data-src') + '&offset=' + offset, { credentials: 'same-origin' })
                .then(function (response) {
                    return response.ok ? response.text() : '';
                })
                .then(function (html) {
                    var added = $($.parseHTML(html.trim())).filter('.archive-item');
                    $content.append(added);
                    offset += added.length;
                    $btn.attr('data-offset', offset);
                    if (!added.length || offset >= total) {
                        $btn.closest('.load-more-container').hide();
                    }
                })
                .catch(function () { /* leave the button for a retry */ })
                .then(function () {
                    $btn.prop('disabled', false);
                });
        });
    }

    /* ------------------------------------------------------------------ *
     * Organization page: per-section "load more". Every card is already in
     * the page; the button shows the next data-step hidden (.is-deferred)
     * cards of its own section and goes away when none are left.
     * ------------------------------------------------------------------ */
    function setupRevealMore() {
        $('.reveal-more-btn').on('click', function () {
            var $btn = $(this);
            var step = parseInt($btn.attr('data-step'), 10) || 8;
            var $hidden = $btn.closest('.result-section').find('.archive-item.is-deferred');
            $hidden.slice(0, step).removeClass('is-deferred');
            if ($hidden.length <= step) {
                $btn.closest('.load-more-container').hide();
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * Copy-email button (Contact). Ready for the Contact page.
     * ------------------------------------------------------------------ */
    function setupCopyEmail() {
        $('.copy-email-btn').on('click', function () {
            var email = $(this).attr('data-email');
            if (!email) {
                return;
            }
            var $btn = $(this);
            var done = function () {
                var original = $btn.attr('data-label-default') || $btn.text();
                $btn.text($btn.attr('data-label-copied') || 'הועתק');
                setTimeout(function () { $btn.text(original); }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(email).then(done).catch(function () {});
            } else {
                var tmp = document.createElement('input');
                tmp.value = email;
                document.body.appendChild(tmp);
                tmp.select();
                try { document.execCommand('copy'); done(); } catch (err) {}
                document.body.removeChild(tmp);
            }
        });
    }
})(jQuery);
