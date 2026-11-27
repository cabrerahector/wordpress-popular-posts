'use strict';

/**
 * Stats screen
 */
const wppChartContainer = document.getElementById('wpp-chart');

if ( wppChartContainer && WPPChart.canRender() ) {
    WPPChart.init('wpp-chart');

    let updatingStats = false;

    const wppBtnStatsConfig = document.getElementById('wpp-stats-config-btn');
    const wppModals = document.querySelectorAll('.wpp-lightbox');
    const wppStatsModal = [...wppModals].filter((modal) => modal.id === 'wpp-stats-config')[0];
    const wppTimeRangeModal = [...wppModals].filter((modal) => modal.id === 'wpp-stats-range')[0];
    const wppTimeRangeOptions = document.getElementById('wpp-time-ranges');
    const wppTimeRangeUnit = document.getElementById('stats_range_time_unit');
    const wppTimeRangeQty = document.getElementById('stats_range_time_quantity');
    const wppListsContainer = document.getElementById('wpp-listing');
    const wppTabComponents = document.querySelectorAll('.wpp-tabs');

    /** Event listeners */
    if ( wppBtnStatsConfig && wppStatsModal ) {
        wppBtnStatsConfig.addEventListener('click', () => {
            closeAllModals();
            wppStatsModal.style.display = 'block';
            wppStatsModal.querySelector('input[id="stats_type"]').focus();
        });

        wppStatsModal.querySelector('.button-secondary').addEventListener('click', () => {
            closeAllModals();
            wppBtnStatsConfig.focus();
        });
    }

    wppTimeRangeOptions.querySelectorAll('li button').forEach((timerRangeBtn) => {
        timerRangeBtn.addEventListener('click', (e) => {
            const me = e.target,
                range = me.dataset.range;

            closeAllModals();

            if ( ! updatingStats && 'custom' !== range ) {
                updatingStats = true;

                wppTimeRangeModal.querySelector('#stats_range_start_date').readonly = true;
                wppTimeRangeModal.querySelector('#stats_range_end_date').readonly = true;

                getChartData(range)
                .then((json) => {
                    updatingStats = false;

                    if ( json ) {
                        const data = json.data;

                        resetTimeRangeBtns();
                        me.parentNode.classList.add('current');
                        me.classList.add('button-primary');

                        updateChart(data);
                        updateLists();
                    }
                });
            } else {
                wppTimeRangeModal.style.display = 'block';
                wppTimeRangeModal.querySelector('.wpp-tabs-container button[aria-selected="true"]').focus();
            }
        });
    });

    wppTimeRangeModal.querySelectorAll('.wpp-lightbox-tabs button').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            const me = e.target;

            wppTimeRangeModal.querySelector('#stats_range_start_date').readonly = ( 'custom-time-range' === me.getAttribute('aria-controls') );
            wppTimeRangeModal.querySelector('#stats_range_end_date').readonly = ( 'custom-time-range' === me.getAttribute('aria-controls') );
        });
    });

    if ( wppTabComponents.length ) {
        wppTabComponents.forEach((tabComponent) => {
            tabComponent.querySelectorAll('.wpp-tabs-container button').forEach((btn) => {
                btn.addEventListener('click', (e) => {
                    const me = e.target,
                        panelID = me.getAttribute('aria-controls');

                    me.setAttribute('aria-selected', 'true');
                    me.setAttribute('tabindex', '0');
                    me.closest('.wpp-tabs').querySelector(`#${panelID}`).classList.add('active');

                    [...me.parentNode.children]
                    .filter((child) => child !== me)
                    .forEach((sibling) => {
                        sibling.setAttribute('aria-selected', 'false');
                        sibling.setAttribute('tabindex', '-1');
                        me.closest('.wpp-tabs').querySelector(`#${sibling.getAttribute('aria-controls')}`).classList.remove('active');
                    });
                });
            });
        });
    }

    wppTimeRangeModal.querySelector('#stats_range_start_date').addEventListener('change', (e) => {
        if ( e.target.value ) {
            wppTimeRangeModal.querySelector('#stats_range_end_date').setAttribute('min', e.target.value);
        }
    });

    wppTimeRangeModal.querySelector('form').addEventListener('submit', (e) => {
        e.preventDefault();

        const submitBtn = wppTimeRangeModal.querySelector('form .button-primary');

        submitBtn.disabled = true;

        getChartData('custom')
        .then((json) => {
            submitBtn.disabled = false;

            if ( json ) {
                const data = json.data;

                closeAllModals();

                resetTimeRangeBtns();

                const customTimeRangeBtn = wppTimeRangeOptions.querySelector('li button[data-range="custom"]');
                customTimeRangeBtn.parentNode.classList.add('current');
                customTimeRangeBtn.classList.remove('button-secondary');
                customTimeRangeBtn.classList.add('button-primary');
                customTimeRangeBtn.focus();

                updateChart(data);
                updateLists();
            }
        });
    });

    wppTimeRangeModal.querySelector('form .button-secondary').addEventListener('click', () => {
        closeAllModals();
        wppTimeRangeOptions.querySelector('li.current button').focus();
    });

    /** Functions */
    const resetTimeRangeBtns = () => {
        wppTimeRangeOptions.querySelectorAll('li button').forEach((timerRangeBtn) => {
            timerRangeBtn.parentNode.classList.remove('current');
            timerRangeBtn.classList.remove('button-primary');
            timerRangeBtn.classList.add('button-secondary');
        });
    };

    const closeAllModals = () => {
        wppModals.forEach((modal) => { modal.style.display = 'none'; });
    };

    const getChartData = async (range) => {
        const args = {
            action: 'wpp_update_chart',
            nonce: wpp_admin_params.nonce,
            range: range,
            time_quantity: wppTimeRangeQty.value,
            time_unit: wppTimeRangeUnit.value
        };

        if (
            'custom' === range
            && ! wppTimeRangeModal.querySelector('#stats_range_start_date').readonly
            && ! wppTimeRangeModal.querySelector('#stats_range_end_date').readonly
            && wppTimeRangeModal.querySelector('#stats_range_start_date').value
            && wppTimeRangeModal.querySelector('#stats_range_end_date').value
        ) {
            args.start_date = wppTimeRangeModal.querySelector('#stats_range_start_date').value;
            args.end_date = wppTimeRangeModal.querySelector('#stats_range_end_date').value;
        }

        const url = ajaxurl + '?' + new URLSearchParams(args).toString();

        try {
            const response = await fetch(url);

            if ( ! response.ok ) {
                throw new Error(`Response status: ${response.status}`);
            }

            const json = await response.json();

            return json;
        } catch (error) {
            console.error(error.message);
        }
    };

    const updateChart = (data) => {
        // Update titles
        wppChartContainer.parentNode.querySelector('p:nth-of-type(1)').innerHTML = data.totals.label_summary;
        wppChartContainer.parentNode.querySelector('p:nth-of-type(2)').innerHTML = data.totals.label_date_range;
        // Update chart
        WPPChart.populate(data);
    };

    const updateList = (listIndex, action, items) => {
        const args = {
            action: action,
            nonce: wpp_admin_params.nonce,
            items: items
        };

        if (
            ! wppTimeRangeModal.querySelector('#stats_range_start_date').readonly
            && ! wppTimeRangeModal.querySelector('#stats_range_end_date').readonly
            && wppTimeRangeModal.querySelector('#stats_range_start_date').value
            && wppTimeRangeModal.querySelector('#stats_range_end_date').value
        ) {
            args.start_date = wppTimeRangeModal.querySelector('#stats_range_start_date').value;
            args.end_date = wppTimeRangeModal.querySelector('#stats_range_end_date').value;
        }

        const url = ajaxurl + '?' + new URLSearchParams(args).toString();

        wppListsContainer.querySelector(`.wpp-tabs-panel:nth-of-type(${listIndex + 1})`).innerHTML = '<span class="spinner"></span>';

        fetch(url)
        .then((response) => {
            return response.text();
        })
        .then((response) => {
            wppListsContainer.querySelector(`.wpp-tabs-panel:nth-of-type(${listIndex + 1})`).innerHTML = response;
        })
        .catch(() => {
            // handle the error
            wppListsContainer.querySelector(`.wpp-tabs-panel:nth-of-type(${listIndex + 1})`).innerHTML = '<p>Error: Could not fetch data.</p>';
        });
    };

    const updateLists = () => {
        updateList(1, 'wpp_get_most_viewed', 'most-viewed');
        updateList(2, 'wpp_get_most_commented', 'most-commented');
        updateList(3, 'wpp_get_trending', 'trending');
    };

    /** Calls / Triggers */
    // Load chart and lists for the current time range
    wppTimeRangeOptions.querySelector('li.current button').click();
}

/**
 * Tools screen
 */
const wppThumbnailSrc = document.getElementById('thumb_source');

// Helper utility to pause execution
const wppSleep = (ms) => new Promise(resolve => setTimeout(resolve, ms));

const wppHandleClearCacheThumbnail = async (onProgress) => {
    let done = false;
    let errorCount = 0;
    const maxRetries = 3;

    while (!done) {
        try {
            const response = await fetch(ajaxurl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams({
                    action: 'wpp_clear_thumbnail',
                    token: wpp_admin_params.nonce_reset_thumbnails
                })
            });

            if ( ! response.ok ) {
                throw new Error(`HTTP server error: ${response.status}`);
            }

            const responseData = await response.json();

            if ( responseData.status !== 'success' ) {
                throw new Error(responseData.message);
            }

            errorCount = 0;
            done = responseData.remaining <= 0;

            if ( typeof onProgress === 'function' ) {
                onProgress({
                    remaining: responseData.remaining,
                    done: done,
                    message: responseData.message
                });
            }

            if ( done ) {
                return { success: true, message: responseData.message };
            } else {
                await wppSleep(300);
            }
        } catch (error) {
            errorCount++;
            console.warn(`Batch failed (${errorCount}/${maxRetries}): ${error.message}`);

            if ( errorCount >= maxRetries ) {
                console.error('Too many sequential failures. Aborting process.');
                // Return failure details so the outer function knows why it stopped
                return { success: false, error: error.message };
            }

            await wppSleep(2000);
        }
    }
};

if ( wppThumbnailSrc ) {
    const wppThumbnailCustomFieldNameRow = document.getElementById('row_custom_field');
    const wppThumbnailCustomFieldImgResizeRow = document.getElementById('row_custom_field_resize');
    const wppThumbnailUploadBtn = document.getElementById('upload_thumb_button');
    const wppThumbnailUploadSrc = document.getElementById('upload_thumb_src');
    const wppThumbnailReview = document.getElementById('thumb-review');
    const wppThumbnailResetBtn = document.getElementById('reset_thumb_button');
    const wppThumbnailCacheDeleteBtn = document.getElementById('wpp-reset-image-cache');
    const wppLogLimitDropdown = document.getElementById('log_limit');
    const wppEnableDataCacheDropdown = document.getElementById('cache');
    const wppCacheOptionsRow = document.getElementById('cache_refresh_interval');
    const wppDataSampling = document.getElementById('sampling');
    const wppSamplingRateRow = document.getElementById('sampling_rate');
    const wppAdminListViewsColumn = document.getElementById('views_column');
    const wppAdminListViewsColumnForPostTypesRow = document.getElementById('views_for_post_types');

    /** Event listeners */
    wppThumbnailSrc.addEventListener('change', (e) => {
        wppThumbnailCustomFieldNameRow.style.display = ( 'custom_field' === e.target.value ) ? 'table-row' : 'none';
        wppThumbnailCustomFieldImgResizeRow.style.display = ( 'custom_field' === e.target.value ) ? 'table-row' : 'none';
    });

    wppThumbnailUploadBtn.addEventListener('click', () => {
        const custom_uploader = wp.media({
            title: 'WP Popular Posts',
            library: { type: 'image' },
            button: { text: wpp_admin_params.label_media_upload_button },
            id: 'library-' + (Math.floor(Math.random() * 10) + 1),
            multiple: false
        }).on('select', () => {
            const attachment = custom_uploader.state().get('selection').first().toJSON();
            wppThumbnailUploadSrc.value = attachment.url;

            const img = new Image();
            img.onload = function() {
                wppThumbnailReview.innerHTML = '';
                wppThumbnailReview.append(this);
            }
            img.src = attachment.url;
        })
        .open();
    });

    wppThumbnailResetBtn.addEventListener('click', () => resetDefaultThumbnail());

    wppThumbnailCacheDeleteBtn.addEventListener('click', (e) => onClearCacheButtonClick(e));

    wppLogLimitDropdown.addEventListener('change', (e) => {
        const me = e.target,
            siblings = me.parentNode.querySelectorAll('label, .description'),
            brTags = me.parentNode.querySelectorAll('br');

        siblings.forEach((elem) => {
            elem.style.display = ( 1 == me.value ) ? ( elem.classList.contains('description') ? 'block' : 'inline-block') : 'none';
        });
        brTags.forEach((elem) => {
            elem.style.display = ( 1 == me.value ) ? 'none' : 'block';
        });
    });

    wppEnableDataCacheDropdown.addEventListener('change', (e) => {
        wppCacheOptionsRow.querySelector('#cache_too_long').style.display = 'none';
        wppCacheOptionsRow.style.display = ( 1 == e.target.value ) ? 'table-row' : 'none';
    });

    wppCacheOptionsRow.querySelector('#cache_interval_value').addEventListener('input', (e) => {
        if ( isNaN(e.target.value) ) {
            e.target.value = 1;
        }

        if ( e.target.reportValidity() ) {
            isCachingDataForTooLong();
        }
    });

    wppCacheOptionsRow.querySelector('#cache_interval_time').addEventListener('change', () => isCachingDataForTooLong());

    wppDataSampling.addEventListener('change', (e) => {
        wppSamplingRateRow.style.display = ( '1' === e.target.value ) ? 'table-row' : 'none';
    });

    wppAdminListViewsColumn.addEventListener('change', (e) => {
        wppAdminListViewsColumnForPostTypesRow.style.display = ( '1' === e.target.value ) ? 'table-row' : 'none';
    });

    /** Functions */
    const resetDefaultThumbnail = () => {
        fetch(ajaxurl + '?action=wpp_reset_thumbnail')
        .then((response) => {
            return response.text();
        })
        .then((thumb_url) => {
            const img = new Image();
            img.onload = function() {
                wppThumbnailReview.innerHTML = '';
                wppThumbnailReview.append(this);
            }
            img.src = thumb_url;
        })
        .catch(() => {
            // handle the error
        });
    };

    const onClearCacheButtonClick = async (e) => {
        if ( confirm(wpp_admin_params.text_confirm_image_cache_reset + " \n\n"  + wpp_admin_params.text_continue) ) {
            const button = e.target;
            const statusText = document.querySelector('#wpp-cache-status');
            const clearCacheWarning = document.querySelector('#wpp-empty-image-cache-warning');

            if ( clearCacheWarning ) {
                clearCacheWarning.querySelector('.notice-dismiss').click();
            }

            button.disabled = true;
            statusText.textContent = 'Starting thumbnail cache cleanup...';

            const result = await wppHandleClearCacheThumbnail((progress) => {
                if ( ! progress.done ) {
                    statusText.textContent = progress.message;
                }
            });

            statusText.textContent = result.success ? result.message : result.error;

            button.disabled = false;
        }
    };


    const isCachingDataForTooLong = () => {
        const cacheInternalValue = parseInt(wppCacheOptionsRow.querySelector('#cache_interval_value').value, 10);
        const cacheIntervalTimeUnit = wppCacheOptionsRow.querySelector('#cache_interval_time').value;

        if (
            ('hour' === cacheIntervalTimeUnit && cacheInternalValue > 72 )
            || ('day' === cacheIntervalTimeUnit && cacheInternalValue > 3 )
            || ('week' === cacheIntervalTimeUnit && cacheInternalValue > 1 )
            || ('month' === cacheIntervalTimeUnit && cacheInternalValue >= 1 )
            || ('year' === cacheIntervalTimeUnit && cacheInternalValue >= 1 )
        ) {
            wppCacheOptionsRow.querySelector('#cache_too_long').style.display = 'block';
        } else {
            wppCacheOptionsRow.querySelector('#cache_too_long').style.display = 'none';
        }
    };
}
