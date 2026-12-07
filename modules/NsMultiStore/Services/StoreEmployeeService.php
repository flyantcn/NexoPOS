<?php

namespace Modules\NsMultiStore\Services;

use App\Exceptions\NotEnoughPermissionException;
use App\Models\Role;
use App\Models\User;
use App\Models\UserAttribute;
use App\Models\UserRoleRelation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Mail\StoreEmployeeInvitationMail;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\UserStoreRelation;

class StoreEmployeeService
{
    /**
     * Create an employee for one store and send an invitation email.
     *
     * The role is hardcoded on the server side: a store administrator can
     * never promote an employee to an administrator by crafting the request.
     *
     * @param  array<string, mixed>  $data  Only username/email/first_name/last_name
     */
    public function createForStore( array $data, Store $store ): User
    {
        $authorId = request()->user()?->id ?? Auth::id();

        $role = Role::namespace( Role::STORECASHIER );

        if ( ! $role instanceof Role ) {
            abort( 500, __m( 'The store cashier role is missing.', 'NsMultiStore' ) );
        }

        $token = Str::random( 20 );

        /**
         * The transaction covers all four tables. The invitation email is
         * intentionally sent outside the transaction: an SMTP failure must
         * never roll back a successfully created account.
         */
        $user = DB::transaction( function () use ( $data, $store, $role, $token, $authorId ): User {
            $user = new User;
            $user->username = $data[ 'username' ];
            $user->email = $data[ 'email' ];
            $user->first_name = $data[ 'first_name' ] ?? '';
            $user->last_name = $data[ 'last_name' ] ?? '';
            $user->password = Hash::make( Str::random( 60 ) );
            $user->active = false;
            $user->activation_token = $token;
            $user->activation_expiration = now()->addMinutes( 30 );
            $user->save();

            $attribute = new UserAttribute;
            $attribute->user_id = $user->id;
            $attribute->save();

            $roleRelation = new UserRoleRelation;
            $roleRelation->user_id = $user->id;
            $roleRelation->role_id = $role->id;
            $roleRelation->save();

            $relation = new UserStoreRelation;
            $relation->user_id = $user->id;
            $relation->store_id = $store->id;
            $relation->role_namespace = Role::STORECASHIER;
            $relation->author_id = $authorId;
            $relation->uuid = (string) Str::uuid();
            $relation->save();

            return $user;
        } );

        try {
            Mail::to( $user->email )->send( new StoreEmployeeInvitationMail( $user ) );
        } catch ( \Throwable $exception ) {
            Log::error( 'NsMultiStore: failed to send employee invitation', [
                'user_id' => $user->id,
                'store_id' => $store->id,
                'error' => $exception->getMessage(),
            ] );
        }

        Log::info( 'NsMultiStore: employee created', [
            'user_id' => $user->id,
            'store_id' => $store->id,
            'author_id' => $authorId,
        ] );

        return $user;
    }

    /**
     * Re-send an invitation without exposing the token to the store admin.
     */
    public function resendInvitation( User $user, Store $store ): void
    {
        if ( $user->active ) {
            throw new NotEnoughPermissionException(
                __m( 'This employee has already activated his account.', 'NsMultiStore' )
            );
        }

        if ( empty( $user->activation_token ) ) {
            $user->activation_token = Str::random( 20 );
            $user->activation_expiration = now()->addMinutes( 30 );
            $user->save();
        }

        try {
            Mail::to( $user->email )->send( new StoreEmployeeInvitationMail( $user ) );
        } catch ( \Throwable $exception ) {
            Log::error( 'NsMultiStore: failed to resend employee invitation', [
                'user_id' => $user->id,
                'store_id' => $store->id,
                'error' => $exception->getMessage(),
            ] );
        }
    }
}
