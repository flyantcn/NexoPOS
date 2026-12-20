@extends( 'layout.dashboard' )

@section( 'layout.dashboard.body' )
<div class="h-full flex flex-col flex-auto">
    @include( Hook::filter( 'ns-dashboard-header-file', '../common/dashboard-header' ) )
    <div class="px-4 flex-auto flex flex-col" id="dashboard-content">
        @include( 'common.dashboard.title' )

        <ns-settings
            url="{{ ns()->url( '/api/ns-multistore/my-store/settings/pos' ) }}">
        </ns-settings>
    </div>
</div>
@endsection
