@component('mail::message')
# {{ __( 'Store Invitation' ) }}

{!!
    sprintf(
        __( 'You have been invited to join "%s" as a store employee. Please set your password to activate your account.' ),
        ns()->option->get( 'ns_store_name' )
    )
!!}

@component('mail::button', ['url' => route( 'ns.new-password', [
    'user'  =>  $user->id,
    'token' =>  $user->activation_token
]) ])
{{ __( 'Set Your Password' ) }}
@endcomponent

{{ __( 'If you did not expect this invitation, please ignore this email.' ) }}
@endcomponent
