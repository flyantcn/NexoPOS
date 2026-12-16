@extends( 'layout.dashboard' )

@section( 'layout.dashboard.body' )
<div class="h-full flex flex-col flex-auto">
    @include( Hook::filter( 'ns-dashboard-header-file', '../common/dashboard-header' ) )
    <div class="px-4 flex-auto flex flex-col" id="dashboard-content">
        @include( 'common.dashboard.title' )

        <div id="product-import-tasks" class="ns-box rounded shadow mb-4 hidden">
            <div class="ns-box-body p-4">
                <h4 class="font-semibold mb-2">{{ __( 'Recent import tasks' ) }}</h4>
                <div id="product-import-tasks-list" class="text-sm"></div>
            </div>
        </div>

        <div class="ns-box rounded shadow">
            <div class="ns-box-body p-4">
                <p class="mb-2">{{ __( 'Upload a CSV file (UTF-8, UTF-16 or GB18030). Required columns:' ) }} {{ $requiredColumns }}</p>
                <p class="mb-2">{{ __( 'Optional columns:' ) }} {{ $optionalColumns }}</p>
                <p class="mb-4">{{ __( 'SKU conflicts are checked within the visible store scope and get -2, -3 suffixes. Products from other stores can reuse the same SKU.' ) }}</p>

                <input type="file" id="product-import-file" accept=".csv,text/csv" class="mb-4 w-full rounded border border-input-edge bg-input-background text-fontcolor p-2"/>
                <div class="flex flex-wrap gap-2">
                    <div class="ns-button">
                        <a href="{{ $templateUrl }}" class="rounded-lg px-3 py-2 shadow">{{ __( 'Download Template' ) }}</a>
                    </div>
                    <div class="ns-button info">
                        <button type="button" id="product-import-upload" class="rounded-lg px-3 py-2 shadow">{{ __( 'Upload' ) }}</button>
                    </div>
                    <div class="ns-button success">
                        <button type="button" id="product-import-submit" class="rounded-lg px-3 py-2 shadow" disabled>{{ __( 'Import' ) }}</button>
                    </div>
                </div>

                <div id="product-import-feedback" class="mt-4 text-sm"></div>
                <div id="product-import-progress" class="mt-4 hidden">
                    <div class="h-2 w-full overflow-hidden rounded bg-input-background">
                        <div id="product-import-progress-bar" class="h-full bg-blue-600 transition-all" style="width:0%"></div>
                    </div>
                    <div id="product-import-progress-text" class="mt-1 text-xs"></div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section( 'layout.dashboard.footer' )
    @parent
    <script>
    ( function () {
        let uploadedPath     = null;
        let uploadedFileName = null;
        let progressTimer    = null;
        let restoredTasks    = [];

        const progressUrl = @json( $progressUrl );
        const tasksUrl    = @json( $tasksUrl );
        const taskPollers = new Map();

        const getFileInput = () => document.getElementById( 'product-import-file' );
        const getSubmitBtn = () => document.getElementById( 'product-import-submit' );
        const getFeedback  = () => document.getElementById( 'product-import-feedback' );
        const getProgress  = () => document.getElementById( 'product-import-progress' );
        const getTasks     = () => document.getElementById( 'product-import-tasks' );
        const getTaskList  = () => document.getElementById( 'product-import-tasks-list' );

        const escapeHtml = ( value ) => String( value ?? '' ).replace( /[&<>"']/g, ( character ) => ( {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[ character ] ) );

        const show = ( message, isError ) => {
            const feedback = getFeedback();

            if ( ! feedback ) {
                return;
            }

            feedback.innerHTML = '<div class="ns-notice ' + ( isError ? 'error' : 'success' ) + '">' + message + '</div>';
        };

        const showText = ( message, isError ) => show( escapeHtml( message ), isError );

        const resetFileSelection = () => {
            const fileInput = getFileInput();

            if ( fileInput ) {
                fileInput.value = '';
            }

            const submitBtn = getSubmitBtn();

            if ( submitBtn ) {
                submitBtn.disabled = true;
            }

            uploadedPath = null;
            uploadedFileName = null;
        };

        const setProgress = ( label, percentage, detail ) => {
            const wrapper = getProgress();

            if ( ! wrapper ) {
                return;
            }

            const width = Math.max( 0, Math.min( 100, Number( percentage ) || 0 ) );
            const bar = document.getElementById( 'product-import-progress-bar' );
            const text = document.getElementById( 'product-import-progress-text' );

            wrapper.classList.remove( 'hidden' );

            if ( bar ) {
                bar.style.width = width + '%';
            }

            if ( text ) {
                text.textContent = label + ( detail ? ' · ' + detail : '' ) + ' ' + width + '%';
            }
        };

        const stopPolling = () => {
            if ( progressTimer ) {
                clearInterval( progressTimer );
                progressTimer = null;
            }
        };

        const progressLabels = {
            queued: @json( __( 'Queued' ) ),
            running: @json( __( 'Importing' ) ),
            done: @json( __( 'Import complete' ) ),
            failed: @json( __( 'Import failed' ) )
        };

        const taskStatusClasses = {
            queued: 'bg-gray-500',
            running: 'bg-blue-600',
            done: 'bg-green-600',
            failed: 'bg-red-600'
        };

        const pollProgress = ( token ) => {
            stopPolling();

            progressTimer = setInterval( () => {
                window.nsHttpClient.get( progressUrl.replace( '__TOKEN__', encodeURIComponent( token ) ) ).subscribe( {
                    next: ( response ) => {
                        const state = response?.data || response;
                        const total = Number( state.total ) || 0;
                        const processed = Number( state.processed ) || 0;
                        const percentage = total > 0 ? Math.round( processed * 100 / total ) : 0;
                        const label = progressLabels[ state.status ] || @json( __( 'Import progress' ) );
                        let detail = '';

                        if ( total > 0 ) {
                            detail = @json( __( 'Row {processed} of {total}' ) )
                                .replace( '{processed}', processed )
                                .replace( '{total}', total );
                        }

                        if ( state.status === 'done' && state.success !== undefined && state.failed !== undefined ) {
                            detail = @json( __( 'Import summary: {success} created, {skipped} skipped, {failed} failed.' ) )
                                .replace( '{success}', state.success )
                                .replace( '{skipped}', state.skipped || 0 )
                                .replace( '{failed}', state.failed );
                        }

                        if ( state.status === 'failed' ) {
                            detail = state.message || detail;
                        }

                        setProgress( label, state.status === 'done' ? 100 : percentage, detail );

                        if ( state.status === 'done' || state.status === 'failed' ) {
                            stopPolling();

                            if ( state.status === 'done' ) {
                                let doneMessage = escapeHtml( detail );

                                if ( state.errorCsvUrl ) {
                                    doneMessage += ' <a class="underline" href="' + escapeHtml( state.errorCsvUrl ) + '">' + @json( __( 'Download Error CSV' ) ) + '</a>';
                                }

                                show( doneMessage, state.failed > 0 );
                            }

                            if ( state.status === 'failed' ) {
                                let failureMessage = escapeHtml( state.message || @json( __( 'Import failed' ) ) );

                                if ( state.errorCsvUrl ) {
                                    failureMessage += ' <a class="underline" href="' + escapeHtml( state.errorCsvUrl ) + '">' + @json( __( 'Download Error CSV' ) ) + '</a>';
                                }

                                show( failureMessage, true );
                            }
                        }
                    },
                    error: () => {}
                } );
            }, 600 );
        };

        const renderImportTasks = () => {
            const container = getTasks();
            const list = getTaskList();

            if ( ! container || ! list ) {
                return;
            }

            if ( ! restoredTasks.length ) {
                container.classList.add( 'hidden' );
                list.innerHTML = '';
                return;
            }

            container.classList.remove( 'hidden' );

            const activeCount = restoredTasks.filter( ( task ) => [ 'queued', 'running' ].includes( task?.progress?.status ) ).length;
            let html = '';

            if ( activeCount > 0 ) {
                html += '<div class="ns-notice info mb-3">'
                    + @json( __( '{count} import task(s) are still processing.' ) ).replace( '{count}', activeCount )
                    + '</div>';
            }

            html += '<div class="overflow-x-auto"><table class="w-full text-left text-sm">';
            html += '<thead><tr class="font-semibold">';
            html += '<th class="py-2 pr-3">' + @json( __( 'File' ) ) + '</th>';
            html += '<th class="py-2 pr-3">' + @json( __( 'Created' ) ) + '</th>';
            html += '<th class="py-2 pr-3">' + @json( __( 'Status' ) ) + '</th>';
            html += '<th class="py-2 pr-3">' + @json( __( 'Progress' ) ) + '</th>';
            html += '<th class="py-2">' + @json( __( 'Action' ) ) + '</th>';
            html += '</tr></thead><tbody>';

            restoredTasks.forEach( ( task ) => {
                const progress = task.progress || {};
                const status = progress.status || 'unknown';
                const label = progressLabels[ status ] || @json( __( 'History' ) );
                const badgeClass = taskStatusClasses[ status ] || 'bg-gray-500';
                const total = Number( progress.total ) || 0;
                const processed = Number( progress.processed ) || 0;
                const percentage = total > 0 ? Math.round( processed * 100 / total ) : 0;
                const progressText = total > 0
                    ? processed + ' / ' + total + ' (' + percentage + '%)'
                    : @json( __( 'No progress data' ) );
                let action = '<span class="text-muted">—</span>';

                if ( progress.errorCsvUrl ) {
                    action = '<a class="underline" href="' + escapeHtml( progress.errorCsvUrl ) + '">'
                        + @json( __( 'Download Error CSV' ) ) + '</a>';
                }

                html += '<tr class="border-t border-input-edge">';
                html += '<td class="py-2 pr-3">' + escapeHtml( task.fileName || task.filePath ) + '</td>';
                html += '<td class="py-2 pr-3">' + escapeHtml( task.createdAt ) + '</td>';
                html += '<td class="py-2 pr-3"><span class="inline-block rounded px-2 py-1 text-white ' + badgeClass + '">' + escapeHtml( label ) + '</span></td>';
                html += '<td class="py-2 pr-3">' + escapeHtml( progressText ) + '</td>';
                html += '<td class="py-2">' + action + '</td>';
                html += '</tr>';
            } );

            html += '</tbody></table></div>';
            list.innerHTML = html;
        };

        const stopTaskPolling = ( token ) => {
            const timer = taskPollers.get( token );

            if ( timer ) {
                clearInterval( timer );
                taskPollers.delete( token );
            }
        };

        const startTaskPolling = ( token ) => {
            if ( taskPollers.has( token ) ) {
                return;
            }

            const timer = setInterval( () => {
                window.nsHttpClient.get( progressUrl.replace( '__TOKEN__', encodeURIComponent( token ) ) ).subscribe( {
                    next: ( response ) => {
                        const state = response?.data || response;
                        const task = restoredTasks.find( ( item ) => item.token === token );

                        if ( task ) {
                            task.progress = state;
                            renderImportTasks();
                        }

                        if ( state.status === 'done' || state.status === 'failed' ) {
                            stopTaskPolling( token );
                        }
                    },
                    error: () => {}
                } );
            }, 600 );

            taskPollers.set( token, timer );
        };

        const restoreImportTasks = () => {
            if ( ! window.nsHttpClient || typeof window.nsHttpClient.get !== 'function' ) {
                return;
            }

            try {
                window.nsHttpClient.get( tasksUrl ).subscribe( {
                    next: ( response ) => {
                        const tasks = response?.data;

                        if ( ! Array.isArray( tasks ) || tasks.length === 0 ) {
                            return;
                        }

                        restoredTasks = tasks;
                        renderImportTasks();

                        restoredTasks.forEach( ( task ) => {
                            const status = task?.progress?.status;

                            if ( status === 'queued' || status === 'running' ) {
                                startTaskPolling( task.token );
                            }
                        } );
                    },
                    error: () => {}
                } );
            } catch ( error ) {
                console.warn( 'Import task restore failed.', error );
            }
        };

        document.addEventListener( 'click', ( event ) => {
            const button = event.target.closest?.( '#product-import-upload' );

            if ( ! button ) {
                return;
            }

            const fileInput = getFileInput();

            if ( ! fileInput || ! fileInput.files.length ) {
                show( @json( __( 'Please choose a CSV file first.' ) ), true );
                return;
            }

            uploadedFileName = fileInput.files[ 0 ].name;

            const payload = new FormData();
            payload.append( 'file', fileInput.files[ 0 ] );
            button.disabled = true;

            window.nsHttpClient.post( @json( $uploadUrl ), payload, {
                headers: { 'Content-Type': 'multipart/form-data' },
                onUploadProgress: ( event ) => {
                    if ( event && event.total ) {
                        setProgress( @json( __( 'Uploading' ) ), Math.round( event.loaded * 100 / event.total ) );
                    }
                }
            } ).subscribe( {
                next: ( result ) => {
                    button.disabled = false;
                    uploadedPath = result.data.filePath;

                    const submitBtn = getSubmitBtn();

                    if ( submitBtn ) {
                        submitBtn.disabled = false;
                    }

                    setProgress( @json( __( 'Upload complete' ) ), 100 );

                    show(
                        @json( __( 'Uploaded {rows} row(s).' ) ).replace( '{rows}', result.data.rows )
                        + ' ' + @json( __( 'File: {file}' ) ).replace( '{file}', escapeHtml( uploadedFileName || result.data.fileName || '' ) )
                        + ( result.data.async ? ' ' + @json( __( 'This import will run in the background.' ) ) : '' ),
                        false
                    );
                },
                error: ( error ) => {
                    button.disabled = false;
                    showText( error?.message || @json( __( 'Upload failed.' ) ), true );
                }
            } );
        } );

        document.addEventListener( 'click', ( event ) => {
            const button = event.target.closest?.( '#product-import-submit' );

            if ( ! button || button.disabled ) {
                return;
            }

            if ( ! uploadedPath ) {
                return;
            }

            button.disabled = true;

            const token = 'import-' + Date.now() + '-' + Math.random().toString( 36 ).slice( 2 );
            setProgress( @json( __( 'Preparing import' ) ), 0 );
            pollProgress( token );

            window.nsHttpClient.post( @json( $importUrl ), {
                filePath: uploadedPath,
                importToken: token,
                fileName: uploadedFileName || uploadedPath.split( '/' ).pop()
            } ).subscribe( {
                next: ( result ) => {
                    const data = result.data || {};

                    const task = {
                        token: token,
                        filePath: uploadedPath,
                        fileName: uploadedFileName || uploadedPath.split( '/' ).pop(),
                        createdAt: new Date().toISOString(),
                        progress: data.mode === 'queued'
                            ? { status: 'queued', processed: 0, total: data.rows || 0 }
                            : {
                                status: 'done',
                                success: data.success,
                                skipped: data.skipped,
                                failed: data.failed,
                                total: data.total || ( ( Number( data.success ) || 0 ) + ( Number( data.skipped ) || 0 ) + ( Number( data.failed ) || 0 ) ),
                                errorCsvUrl: data.errorCsvUrl
                            }
                    };

                    restoredTasks.unshift( task );
                    renderImportTasks();

                    if ( data.mode === 'queued' ) {
                        button.disabled = false;
                        showText(
                            data.message || @json( __( 'The import has been queued. You will be notified when it completes.' ) ),
                            false
                        );
                        startTaskPolling( token );
                        resetFileSelection();

                        return;
                    }

                    stopPolling();
                    button.disabled = false;
                    setProgress( @json( __( 'Import complete' ) ), 100 );
                    resetFileSelection();

                    let message = escapeHtml( data.message || @json( __( 'Import completed.' ) ) );

                    if ( data.mode === 'sync' ) {
                        message = @json( __( 'Import summary: {success} created, {skipped} skipped, {failed} failed.' ) )
                            .replace( '{success}', escapeHtml( data.success ) )
                            .replace( '{skipped}', escapeHtml( data.skipped || 0 ) )
                            .replace( '{failed}', escapeHtml( data.failed ) );
                    }

                    if ( Array.isArray( data.skippedRows ) && data.skippedRows.length ) {
                        message += '<div class="mt-2 font-semibold">' + @json( __( 'Skipped (already exists)' ) ) + '</div><ul class="list-disc pl-5 mt-1">';

                        data.skippedRows.forEach( ( row ) => {
                            message += '<li>'
                                + @json( __( 'Line {line}' ) ).replace( '{line}', escapeHtml( row.line ) )
                                + '：' + escapeHtml( row.reason )
                                + '</li>';
                        } );

                        message += '</ul>';
                    }

                    if ( Array.isArray( data.notices ) && data.notices.length ) {
                        message += '<div class="mt-2 font-semibold">' + @json( __( 'Automatic adjustments' ) ) + '</div><ul class="list-disc pl-5 mt-1">';

                        data.notices.forEach( ( notice ) => {
                            message += '<li>'
                                + @json( __( 'Line {line}' ) ).replace( '{line}', escapeHtml( notice.line ) )
                                + '：' + escapeHtml( notice.reason )
                                + '</li>';
                        } );

                        message += '</ul>';
                    }

                    if ( Array.isArray( data.errors ) && data.errors.length ) {
                        message += '<div class="mt-2 font-semibold">' + @json( __( 'Error details' ) ) + '</div><ul class="list-disc pl-5 mt-1">';

                        data.errors.forEach( ( error ) => {
                            message += '<li>'
                                + @json( __( 'Line {line}' ) ).replace( '{line}', escapeHtml( error.line ) )
                                + ' [' + escapeHtml( error.column ) + ']：' + escapeHtml( error.reason )
                                + '</li>';
                        } );

                        message += '</ul>';
                    }

                    if ( data.errorCsvUrl ) {
                        message += ' <a class="underline" href="' + escapeHtml( data.errorCsvUrl ) + '">' + @json( __( 'Download Error CSV' ) ) + '</a>';
                    }

                    show( message, data.mode === 'sync' && data.failed > 0 );
                },
                error: ( error ) => {
                    stopPolling();
                    button.disabled = false;
                    showText( error?.message || @json( __( 'Import failed' ) ), true );
                }
            } );
        } );

        const waitForHttpClient = ( callback, attempts = 30, interval = 100 ) => {
            const http = window.nsHttpClient;

            if ( http && typeof http.get === 'function' ) {
                callback();
                return;
            }

            if ( attempts <= 0 ) {
                console.warn( 'Import task restore skipped: nsHttpClient not available after retries.' );
                return;
            }

            window.setTimeout(
                () => waitForHttpClient( callback, attempts - 1, interval ),
                interval
            );
        };

        const scheduleRestoreImportTasks = () => {
            const run = () => waitForHttpClient( () => {
                try {
                    restoreImportTasks();
                } catch ( error ) {
                    console.warn( 'Import task restore failed.', error );
                }
            } );

            if ( document.readyState === 'complete' ) {
                run();
                return;
            }

            window.addEventListener( 'load', run, { once: true } );
        };

        scheduleRestoreImportTasks();
    } )();
    </script>
@endsection
