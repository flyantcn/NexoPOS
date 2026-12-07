@extends( 'layout.dashboard' )

@section( 'layout.dashboard.body' )
<div class="h-full flex flex-col flex-auto">
    @include( Hook::filter( 'ns-dashboard-header-file', '../common/dashboard-header' ) )
    <div class="px-4 flex-auto flex flex-col" id="dashboard-content">
        @include( 'common.dashboard.title' )

        @if( request()->query( 'created' ) === '1' )
            <div class="ns-notice success mb-4">{{ __m( 'The employee has been invited successfully.', 'NsMultiStore' ) }}</div>
            <script>
                if (location.search.includes('created=1')) {
                    history.replaceState({}, '', location.pathname);
                }
            </script>
        @endif

        <ns-crud-form
            src="{{ ns()->url( '/api/crud/ns.multistore.store-employees/form-config' ) }}"
            submit-url="{{ ns()->route( 'ns.multistore.my-store.employees.store' ) }}"
            submit-method="POST">
            <template v-slot:title>{{ __m( 'Add Employee', 'NsMultiStore' ) }}</template>
            <template v-slot:save>{{ __m( 'Send Invitation', 'NsMultiStore' ) }}</template>
            <template v-slot:error-required>{{ __( 'This field is required' ) }}</template>
            <template v-slot:error-invalid>{{ __( 'The form is not valid. Please check it and try again' ) }}</template>
        </ns-crud-form>

        <ns-crud src="{{ ns()->url( '/api/crud/ns.multistore.users-stores' ) }}"></ns-crud>
    </div>
</div>
@endsection
