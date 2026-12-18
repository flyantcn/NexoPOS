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

                <input type="file" id="product-import-file" accept=".csv,text/csv" multiple class="mb-4 w-full rounded border border-input-edge bg-input-background text-fontcolor p-2"/>
                <ul id="product-import-selected-files" class="mb-4 ml-5 list-disc text-sm hidden"></ul>
                <label class="mb-4 flex items-center gap-2 text-sm" for="product-import-auto-create-categories">
                    <input type="checkbox" id="product-import-auto-create-categories" checked/>
                    <span>{{ __( 'Auto-create categories when they do not exist' ) }}</span>
                </label>
                <div class="flex flex-wrap gap-2">
                    <div class="ns-button">
                        <a href="{{ $templateUrl }}" class="rounded-lg px-3 py-2 shadow">{{ __( 'Download Template' ) }}</a>
                    </div>
                    <div class="ns-button info">
                        <button type="button" id="product-import-upload" class="rounded-lg px-3 py-2 shadow">{{ __( 'Upload and Import' ) }}</button>
                    </div>
                    <div class="ns-button success" style="display: none;">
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

        const formatFileSize = ( bytes ) => {
            const size = Number( bytes ) || 0;

            if ( size < 1024 ) {
                return size + ' B';
            }

            if ( size < 1024 * 1024 ) {
                return ( size / 1024 ).toFixed( 1 ) + ' KB';
            }

            return ( size / ( 1024 * 1024 ) ).toFixed( 1 ) + ' MB';
        };

        const renderSelectedFiles = () => {
            const list = document.getElementById( 'product-import-selected-files' );
            const fileInput = getFileInput();

            if ( ! list ) {
                return;
            }

            const files = Array.from( fileInput?.files || [] );

            if ( ! files.length ) {
                list.innerHTML = '';
                list.classList.add( 'hidden' );
                return;
            }

            list.innerHTML = files
                .map( ( file ) => '<li>' + escapeHtml( file.name ) + ' · ' + formatFileSize( file.size ) + '</li>' )
                .join( '' );
            list.classList.remove( 'hidden' );
        };

        const show = ( message, isError ) => {
            const feedback = getFeedback();

            if ( ! feedback ) {
                return;
            }

            feedback.innerHTML = '<div class="ns-notice ' + ( isError ? 'error' : 'success' ) + '">' + message + '</div>';
        };

        const showText = ( message, isError ) => show( escapeHtml( message ), isError );

        const postViaPromise = ( url, payload, options ) => new Promise( ( resolve, reject ) => {
            window.nsHttpClient.post( url, payload, options || {} ).subscribe( {
                next: resolve,
                error: reject
            } );
        } );

        const uploadFileViaPromise = ( formData, onUploadProgress ) => postViaPromise( @json( $uploadUrl ), formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
            onUploadProgress: onUploadProgress
        } );

        const submitImportViaPromise = ( payload ) => postViaPromise( @json( $importUrl ), payload );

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

        const pollProgress = ( token, fileName ) => {
            stopPolling();

            progressTimer = setInterval( () => {
                window.nsHttpClient.get( progressUrl.replace( '__TOKEN__', encodeURIComponent( token ) ) ).subscribe( {
                    next: ( response ) => {
                        const state = response?.data || response;
                        const total = Number( state.total ) || 0;
                        const processed = Number( state.processed ) || 0;
                        const percentage = total > 0 ? Math.round( processed * 100 / total ) : 0;
                        const statusLabel = progressLabels[ state.status ] || @json( __( 'Import progress' ) );
                        const label = fileName ? statusLabel + ' · ' + fileName : statusLabel;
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
                let progressText;

                if ( status === 'done' && progress.success !== undefined && progress.failed !== undefined ) {
                    progressText = @json( __( 'Import summary: {success} created, {skipped} skipped, {failed} failed.' ) )
                        .replace( '{success}', progress.success )
                        .replace( '{skipped}', progress.skipped || 0 )
                        .replace( '{failed}', progress.failed );
                } else if ( total > 0 ) {
                    progressText = processed + ' / ' + total + ' (' + percentage + '%)';
                } else {
                    progressText = @json( __( 'No progress data' ) );
                }
                let action = '<span class="text-muted">—</span>';

                if ( progress.errorCsvUrl ) {
                    action = '<a class="underline" href="' + escapeHtml( progress.errorCsvUrl ) + '">'
                        + @json( __( 'Download Error CSV' ) ) + '</a>';
                }

                html += '<tr class="border-t border-input-edge">';
                html += '<td class="py-2 pr-3">' + escapeHtml( task.fileName || ( task.filePath ? task.filePath.split( '/' ).pop() : '—' ) ) + '</td>';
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

        const startTaskPolling = ( token, fileName ) => {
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

                        const statusLabel = progressLabels[ state.status ] || @json( __( 'Import progress' ) );
                        const total = Number( state.total ) || 0;
                        const processed = Number( state.processed ) || 0;
                        const detail = total > 0
                            ? @json( __( 'Row {processed} of {total}' ) )
                                .replace( '{processed}', processed )
                                .replace( '{total}', total )
                            : '';
                        const label = fileName ? statusLabel + ' · ' + fileName : statusLabel;
                        setProgress( label, total > 0 ? Math.round( processed * 100 / total ) : 0, detail );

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
                                startTaskPolling( task.token, task.fileName || task.filePath || '' );
                            }
                        } );
                    },
                    error: () => {}
                } );
            } catch ( error ) {
                console.warn( 'Import task restore failed.', error );
            }
        };

        const buildFileLabel = ( current, total, name ) => @json( __( 'Processing file {current}/{total}: {name}' ) )
            .replace( '{current}', current )
            .replace( '{total}', total )
            .replace( '{name}', name );

        const processSingleFile = async ( file, index, total ) => {
            const token = 'import-' + Date.now() + '-' + index + '-' + Math.random().toString( 36 ).slice( 2 );
            const formData = new FormData();
            formData.append( 'file', file );

            const label = buildFileLabel( index + 1, total, file.name );

            const uploadResult = await uploadFileViaPromise( formData, ( progressEvent ) => {
                if ( progressEvent && progressEvent.total ) {
                    const fraction = ( index + ( progressEvent.loaded / progressEvent.total ) ) / total;
                    setProgress( label, Math.round( fraction * 100 ) );
                }
            } );

            const filePath = uploadResult?.data?.filePath;

            if ( ! filePath ) {
                throw new Error( @json( __( 'Upload failed.' ) ) );
            }

            const autoCreateCheckbox = document.getElementById( 'product-import-auto-create-categories' );
            const autoCreate = autoCreateCheckbox ? autoCreateCheckbox.checked : true;

            const importResult = await submitImportViaPromise( {
                filePath: filePath,
                importToken: token,
                fileName: file.name,
                autoCreate: autoCreate
            } );

            const data = importResult?.data || {};
            const task = {
                token: token,
                filePath: filePath,
                fileName: file.name,
                createdAt: new Date().toISOString(),
                progress: data.mode === 'queued'
                    ? { status: 'queued', processed: 0, total: data.rows || uploadResult?.data?.rows || 0 }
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
                startTaskPolling( token, file.name );
            }

            return { data: data, uploadData: uploadResult?.data || {} };
        };

        document.addEventListener( 'click', async ( event ) => {
            const button = event.target.closest?.( '#product-import-upload' );

            if ( ! button || button.disabled ) {
                return;
            }

            const fileInput = getFileInput();
            const files = Array.from( fileInput?.files || [] );

            if ( ! files.length ) {
                showText( @json( __( 'Please choose a CSV file first.' ) ), true );
                return;
            }

            const fileCount = files.length;
            const results = { success: 0, failed: 0 };
            const details = [];

            button.disabled = true;

            for ( let index = 0; index < fileCount; index++ ) {
                const file = files[ index ];
                setProgress( buildFileLabel( index + 1, fileCount, file.name ), Math.round( ( index / fileCount ) * 100 ) );

                try {
                    const result = await processSingleFile( file, index, fileCount );
                    const data = result.data;
                    results.success++;

                    let line = escapeHtml( file.name ) + ': ';

                    if ( data.mode === 'queued' ) {
                        line += escapeHtml( data.message || @json( __( 'The import has been queued. You will be notified when it completes.' ) ) );
                    } else {
                        line += escapeHtml(
                            @json( __( 'Import summary: {success} created, {skipped} skipped, {failed} failed.' ) )
                                .replace( '{success}', data.success )
                                .replace( '{skipped}', data.skipped || 0 )
                                .replace( '{failed}', data.failed )
                        );

                        if ( Number( data.autoCreatedCategories ) > 0 ) {
                            line += ' · ' + escapeHtml(
                                @json( __( 'Auto-created categories: {count}' ) ).replace( '{count}', data.autoCreatedCategories )
                            );
                        }

                        if ( data.errorCsvUrl ) {
                            line += ' <a class="underline" href="' + escapeHtml( data.errorCsvUrl ) + '">' + @json( __( 'Download Error CSV' ) ) + '</a>';
                        }
                    }

                    details.push( '<li>' + line + '</li>' );
                } catch ( error ) {
                    results.failed++;
                    details.push( '<li class="text-red-600">' + escapeHtml( file.name ) + ': '
                        + escapeHtml( error?.message || @json( __( 'Import failed' ) ) ) + '</li>' );
                }
            }

            const batchSummary = @json( __( 'All {total} file(s) processed: {success} success, {failed} failed.' ) )
                .replace( '{total}', fileCount )
                .replace( '{success}', results.success )
                .replace( '{failed}', results.failed );

            setProgress( batchSummary, 100 );

            const message = '<div class="font-semibold">' + escapeHtml( batchSummary ) + '</div>'
                + '<ul class="list-disc pl-5 mt-1">' + details.join( '' ) + '</ul>';

            show( message, results.failed > 0 );

            fileInput.value = '';
            renderSelectedFiles();
            uploadedPath = null;
            uploadedFileName = null;

            const submitBtn = getSubmitBtn();

            if ( submitBtn ) {
                submitBtn.disabled = true;
            }

            button.disabled = false;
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

        document.addEventListener( 'change', ( event ) => {
            if ( event.target.closest?.( '#product-import-file' ) ) {
                renderSelectedFiles();
            }
        } );

        scheduleRestoreImportTasks();
    } )();
    </script>
@endsection
