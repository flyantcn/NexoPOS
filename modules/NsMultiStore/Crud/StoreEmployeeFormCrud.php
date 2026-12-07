<?php

namespace Modules\NsMultiStore\Crud;

use App\Classes\CrudForm;
use App\Classes\CrudTable;
use App\Classes\FormInput;
use App\Services\CrudService;
use Illuminate\Database\Eloquent\Model;
use Modules\NsMultiStore\Models\UserStoreRelation;

/**
 * Form-only CRUD.
 *
 * The form-config endpoint is read with the create permission
 * nexopos.create.own-store-employees to avoid introducing a new permission.
 * The generic list and single-resource endpoints are disabled with 404 so
 * this class only serves the employee creation form.
 */
class StoreEmployeeFormCrud extends CrudService
{
    const AUTOLOAD = true;

    const IDENTIFIER = 'ns.multistore.store-employees';

    protected $table = 'nsmultistore_users_stores_relations';

    protected $model = UserStoreRelation::class;

    public $fillable = [];

    protected $permissions = [
        'create' => false,
        'read' => 'nexopos.create.own-store-employees',
        'update' => false,
        'delete' => false,
    ];

    public function getEntries( $config = [] ): array
    {
        abort( 404 );
    }

    public function findEntry( int|string $id ): ?Model
    {
        abort( 404 );
    }

    public function getLabels(): array
    {
        return CrudTable::labels(
            list_title: __m( 'Employees', 'NsMultiStore' ),
            list_description: __m( 'Manage the employees of the current store.', 'NsMultiStore' ),
            no_entry: __m( 'No employee found', 'NsMultiStore' ),
            create_new: __m( 'Add Employee', 'NsMultiStore' ),
            create_title: __m( 'Add Employee', 'NsMultiStore' ),
            create_description: __m( 'Invite a new employee to join the current store.', 'NsMultiStore' ),
            edit_title: __m( 'Add Employee', 'NsMultiStore' ),
            edit_description: __m( 'Invite a new employee to join the current store.', 'NsMultiStore' ),
            back_to_list: __m( 'Return to Employees', 'NsMultiStore' ),
        );
    }

    public function getForm( $entry = null ): array
    {
        return CrudForm::form(
            main: FormInput::text(
                label: __m( 'Username', 'NsMultiStore' ),
                name: 'username',
                validation: 'required|string|max:255|unique:nexopos_users,username',
            ),
            tabs: CrudForm::tabs(
                CrudForm::tab(
                    label: __m( 'General', 'NsMultiStore' ),
                    identifier: 'general',
                    fields: CrudForm::fields(
                        FormInput::text(
                            label: __m( 'Email', 'NsMultiStore' ),
                            name: 'email',
                            validation: 'required|email|max:255|unique:nexopos_users,email',
                        ),
                        FormInput::text(
                            label: __m( 'First Name', 'NsMultiStore' ),
                            name: 'first_name',
                            validation: 'nullable|string|max:255',
                        ),
                        FormInput::text(
                            label: __m( 'Last Name', 'NsMultiStore' ),
                            name: 'last_name',
                            validation: 'nullable|string|max:255',
                        )
                    )
                )
            )
        );
    }

    public function getLinks(): array
    {
        return [
            'post' => ns()->route( 'ns.multistore.my-store.employees.store' ),
            'list' => ns()->route( 'ns.multistore.my-store.employees.index' ) . '?created=1',
        ];
    }
}
