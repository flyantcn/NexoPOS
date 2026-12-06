<?php

namespace Modules\NsMultiStore\Services;

use App\Exceptions\NotEnoughPermissionException;
use App\Models\Role;
use App\Models\User;
use App\Services\Helper;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\UserStoreRelation;

class StoreService
{
    /**
     * The session key that stores the store currently used.
     */
    const SESSION_KEY = 'ns_multistore_current_store_id';

    /**
     * Only platform super administrators can access every store.
     * Role::ADMIN actual value: 'admin'.
     *
     * Only platform super admin roles belong here. New roles must be added
     * explicitly. Never replace this with a "non empty permissions" check.
     *
     * @var string[]
     */
    const SUPER_ADMIN_ROLES = [ Role::ADMIN ];

    /**
     * Store fields reserved for the platform. A store administrator must
     * never change them, whether through HTTP, API or a service bypass.
     *
     * Shared by StoreCrud::filterPutInputs(), StoreCrud::filterPostInputs()
     * and the Store::updating model event. Keep a single source of truth.
     *
     * @var string[]
     */
    const PROTECTED_STORE_FIELDS = [
        'type',
        'parent_id',
        'status',
        'code',
        'uuid',
        'can_configure_loyalty_rules',
        'can_create_local_campaign',
        'can_view_all_members',
    ];

    /**
     * The store used by the current request.
     */
    protected ?Store $currentStore = null;

    /**
     * The ids of every store visible for the current request.
     *
     * @var int[]
     */
    protected array $visibleStoreIds = [];

    /**
     * Whether the stores table is available. It's cached to avoid
     * a schema lookup on every request.
     */
    protected ?bool $storesAreAvailable = null;

    /**
     * Determine if the stores can be resolved for the current request.
     */
    public function storesAreAvailable(): bool
    {
        if ( $this->storesAreAvailable === null ) {
            $this->storesAreAvailable = Helper::installed() && Schema::hasTable( 'nsmultistore_stores' );
        }

        return $this->storesAreAvailable;
    }

    /**
     * Whether an employee can access every store, regardless of the stores
     * he is explicitly bound to.
     *
     * Only the main administrator (the headquarter) can access every store.
     * A store administrator (store manager) is limited to the stores he is
     * bound to, so the role × store matrix stored on the
     * "nsmultistore_users_stores_relations" table is respected.
     */
    public function hasAccessToAllStores( User $user ): bool
    {
        return $user->roles()
            ->whereIn( 'namespace', self::SUPER_ADMIN_ROLES )
            ->count() > 0;
    }

    /**
     * Determine whether the authenticated user is a platform super admin.
     * Returns false when the request has no authenticated user (CLI, queue,
     * migrations), so callers can decide how to handle those contexts.
     */
    public function currentUserIsSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $this->hasAccessToAllStores( $user );
    }

    /**
     * Returns all the stores an employee is allowed to use.
     *
     * @return Collection<int, Store>
     */
    public function getUserStores( User $user ): Collection
    {
        if ( ! $this->storesAreAvailable() ) {
            return new Collection;
        }

        if ( $this->hasAccessToAllStores( $user ) ) {
            return Store::query()
                ->where( 'status', Store::STATUS_ACTIVE )
                ->get();
        }

        return Store::query()
            ->where( 'status', Store::STATUS_ACTIVE )
            ->whereHas( 'users', fn ( $query ) => $query->where( 'nexopos_users.id', $user->id ) )
            ->get();
    }

    /**
     * Stores that can be offered to the employee binding form. Platform
     * super admins can pick any store; store administrators are limited to
     * the stores they actually manage.
     *
     * @return Collection<int, Store>
     */
    public function getBindableStores( User $user ): Collection
    {
        return $this->getUserStores( $user );
    }

    /**
     * Roles an employee can be given on a store. Store administrators can
     * only assign day-to-day roles, never another administrator role.
     *
     * @return array<string, string>
     */
    public function getAssignableStoreRoles( User $user ): array
    {
        $roles = UserStoreRelation::getRoleNamespaces();

        if ( $this->hasAccessToAllStores( $user ) ) {
            return $roles;
        }

        unset( $roles[ Role::ADMIN ] );
        unset( $roles[ Role::STOREADMIN ] );

        return $roles;
    }

    /**
     * Employee limit for a store. Reserved for future subscription plans.
     * A null value means unlimited and must never be hard coded elsewhere.
     */
    public function getEmployeeLimit( Store $store ): ?int
    {
        return null;
    }

    /**
     * Determine if an employee can use a specific store.
     */
    public function userHasAccess( User $user, Store $store ): bool
    {
        if ( $store->status !== Store::STATUS_ACTIVE ) {
            return false;
        }

        if ( $this->hasAccessToAllStores( $user ) ) {
            return true;
        }

        return $store->users()
            ->where( 'nexopos_users.id', $user->id )
            ->exists();
    }

    /**
     * Returns the role namespace an employee holds on a specific store,
     * as defined by the role × store matrix ("role_namespace" column of the
     * "nsmultistore_users_stores_relations" table).
     *
     * Returns null when the employee isn't bound to the store.
     */
    public function getRoleOnStore( User $user, Store $store ): ?string
    {
        if ( ! $this->storesAreAvailable() ) {
            return null;
        }

        return UserStoreRelation::query()
            ->where( 'user_id', $user->id )
            ->where( 'store_id', $store->id )
            ->value( 'role_namespace' );
    }

    /**
     * Returns every binding of an employee, indexed by the store id, with
     * the role he holds on each store.
     *
     * @return Collection<int, UserStoreRelation>
     */
    public function getUserRoleBindings( User $user ): Collection
    {
        if ( ! $this->storesAreAvailable() ) {
            return new Collection;
        }

        return UserStoreRelation::query()
            ->where( 'user_id', $user->id )
            ->get()
            ->keyBy( 'store_id' );
    }

    /**
     * Whether an employee holds one of the given roles on a specific store.
     *
     * @param string|array<string> $roleNamespaces
     */
    public function hasRoleOnStore( User $user, Store $store, string|array $roleNamespaces ): bool
    {
        $roleOnStore = $this->getRoleOnStore( $user, $store );

        return $roleOnStore !== null && in_array( $roleOnStore, (array) $roleNamespaces, true );
    }

    /**
     * Whether an employee can manage a specific store: he is either the main
     * administrator (headquarter) or holds an administrator/store-administrator
     * role on that store, as defined by the role × store matrix.
     */
    public function canManageStore( User $user, Store $store ): bool
    {
        if ( $this->hasAccessToAllStores( $user ) ) {
            return true;
        }

        return $this->hasRoleOnStore( $user, $store, [ Role::ADMIN, Role::STOREADMIN ] );
    }

    /**
     * Throws a permission error when an employee isn't allowed to use a
     * specific store. Centralises the access check so the permission chain
     * stays consistent across every entry point.
     */
    public function assertUserHasAccess( User $user, Store $store ): void
    {
        if ( ! $this->userHasAccess( $user, $store ) ) {
            throw new NotEnoughPermissionException(
                __m( 'You are not allowed to use this store.', 'NsMultiStore' )
            );
        }
    }

    /**
     * Throws a permission error when an employee isn't allowed to manage a
     * specific store.
     */
    public function assertCanManageStore( User $user, Store $store ): void
    {
        if ( ! $this->canManageStore( $user, $store ) ) {
            throw new NotEnoughPermissionException(
                __m( 'You are not allowed to manage this store.', 'NsMultiStore' )
            );
        }
    }

    /**
     * Throws a permission error when the authenticated employee isn't allowed
     * to manage a specific store. Keeps the two-argument assertion untouched
     * for the existing callers (product isolation, store switching, tests).
     */
    public function assertCanManageCurrentStore( Store $store ): void
    {
        $user = Auth::user();

        if ( ! $user instanceof User ) {
            throw new NotEnoughPermissionException(
                __m( 'You must be logged in to manage a store.', 'NsMultiStore' )
            );
        }

        $this->assertCanManageStore( $user, $store );
    }

    /**
     * Resolve the store that must be used for the current request. The store
     * stored on the session is used as long as the user is allowed to use it,
     * otherwise the first available store is returned.
     */
    public function resolveCurrentStore( ?User $user, ?int $storeId = null ): ?Store
    {
        if ( ! $user instanceof User || ! $this->storesAreAvailable() ) {
            return null;
        }

        $stores = $this->getUserStores( $user );

        if ( $storeId !== null ) {
            $store = $stores->firstWhere( 'id', $storeId );

            if ( $store instanceof Store ) {
                return $store;
            }
        }

        return $stores->first();
    }

    /**
     * Define the store used by the current request and the stores that become
     * visible along with it.
     */
    public function defineCurrentStore( ?Store $store ): void
    {
        $this->currentStore = $store;

        $this->defineVisibleStoreIds(
            $store instanceof Store ? $this->computeVisibleStoreIds( $store ) : []
        );
    }

    /**
     * Returns the ids of every store visible for the current request.
     *
     * @return int[]
     */
    public function getVisibleStoreIds(): array
    {
        return $this->visibleStoreIds;
    }

    /**
     * Define the stores visible for the current request.
     *
     * @param int[] $storeIds
     */
    public function defineVisibleStoreIds( array $storeIds ): void
    {
        $this->visibleStoreIds = array_values( array_unique( array_map( 'intval', $storeIds ) ) );
    }

    /**
     * Compute the stores visible while using a specific store.
     *
     * - a single or franchise store only sees itself (a franchise store is
     *   strongly isolated, its headquarter only receives aggregated reports);
     * - a chain store also sees the other chain stores of its brand, so stock
     *   can be shared across them (cross-store transfer).
     *
     * @return int[]
     */
    public function computeVisibleStoreIds( Store $store ): array
    {
        if ( $store->type === Store::TYPE_SINGLE || $store->type === Store::TYPE_FRANCHISE ) {
            return [ $store->id ];
        }

        if ( $store->type === Store::TYPE_CHAIN ) {
            if ( ! $this->storesAreAvailable() ) {
                return [ $store->id ];
            }

            // 总店：自身 + 所有子店
            if ( $store->parent_id === null ) {
                $children = Store::where( 'parent_id', $store->id )
                    ->where( 'status', Store::STATUS_ACTIVE )
                    ->pluck( 'id' )
                    ->all();

                return array_merge( [ $store->id ], $children );
            }

            // 分店：同 chain root 的全部店铺（含 root）
            $rootId = $store->parent_id;
            $siblings = Store::where( 'parent_id', $rootId )
                ->where( 'status', Store::STATUS_ACTIVE )
                ->pluck( 'id' )
                ->all();

            return array_values( array_unique( array_merge( [ $rootId, $store->id ], $siblings ) ) );
        }

        return [ $store->id ];
    }

    /**
     * Persist the store used for the next requests.
     */
    public function switchToStore( Request $request, Store $store ): void
    {
        if ( $request->hasSession() ) {
            $request->session()->put( self::SESSION_KEY, $store->id );
        }

        $this->defineCurrentStore( $store );
    }

    /**
     * Returns the store resolved for the current request.
     */
    public function getCurrentStore(): ?Store
    {
        return $this->currentStore;
    }

    /**
     * Returns the id of the store resolved for the current request.
     */
    public function getCurrentStoreId(): ?int
    {
        return $this->currentStore?->id;
    }
}
