<?php

namespace Modules\NsMultiStore\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateStoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $tab = $this->input( 'general', [] );
        $tab = is_array( $tab ) ? $tab : [];

        $this->merge( [
            'email' => $this->input( 'email' ) ?? ( $tab[ 'email' ] ?? null ),
            'first_name' => $this->input( 'first_name' ) ?? ( $tab[ 'first_name' ] ?? null ),
            'last_name' => $this->input( 'last_name' ) ?? ( $tab[ 'last_name' ] ?? null ),
        ] );
    }

    /**
     * Only these four fields are accepted from the client. Role and store are
     * always resolved on the server; a crafted role_namespace/store_id can
     * never reach the service.
     *
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'username' => [ 'required', 'string', 'max:255', 'unique:nexopos_users,username' ],
            'email' => [ 'required', 'email', 'max:255', 'unique:nexopos_users,email' ],
            'first_name' => [ 'nullable', 'string', 'max:255' ],
            'last_name' => [ 'nullable', 'string', 'max:255' ],
        ];
    }
}
