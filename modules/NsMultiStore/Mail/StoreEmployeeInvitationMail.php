<?php

namespace Modules\NsMultiStore\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class StoreEmployeeInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public User $user;

    public function __construct( User $user )
    {
        $this->user = $user;
    }

    public function build()
    {
        return $this
            ->subject( __m( 'You have been invited to join the store', 'NsMultiStore' ) )
            ->from( ns()->option->get( 'ns_store_email', 'notifications@nexopos.com' ) )
            ->markdown( 'nsmultistore::mails.store-employee-invitation-mail' );
    }
}
