<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Rules;

use Closure;
use Hypervel\Contracts\Validation\ValidationRule;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspaces\Reach;

class WorkspaceParent implements ValidationRule
{
    /**
     * Run on null and omitted values too: no parent places a workspace at the top of the tree.
     */
    public bool $implicit = true;

    public function __construct(protected Reach $reach, protected int|string|null $current)
    {
    }

    /**
     * Validate that the parent is a workspace beneath the one the request acts in, and not the
     * workspace being moved or one beneath it; only the root has none.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && ! is_int($value) && ! is_string($value)) {
            $fail('The parent workspace must be a workspace key.');

            return;
        }

        if ($value === null || $value === '') {
            // The tree has one root: a workspace may be the root only while there is none, or if it is.
            if ($this->current === null ? Workspaces::scoped()->whereIsRoot()->exists() : ! Workspaces::scoped()->whereIsRoot()->whereKey($this->current)->exists()) {
                $fail('A workspace needs a parent: the tree has one root.');
            }

            return;
        }

        if ($this->current !== null && Workspaces::scoped()->whereIsRoot()->whereKey($this->current)->exists()) {
            $fail('The root workspace cannot be moved.');

            return;
        }

        if (! $this->reach->within()->whereKey($value)->exists()) {
            $fail('The parent workspace is not one the org role covers.');

            return;
        }

        if ($this->current !== null && $this->reach->keysBeneath($this->current)->whereKey($value)->exists()) {
            $fail('A workspace cannot be beneath itself or a workspace beneath it.');

            return;
        }

        if ($this->current !== null && $this->relatesOrgRoles($value)) {
            $fail('The move would leave a user with org roles in workspaces that reference each other.');
        }
    }

    /**
     * Determine whether a user holds an org role in the moved workspace or beneath it and another
     * in the new parent or above it, which the move would make reference each other.
     */
    protected function relatesOrgRoles(int|string $parent): bool
    {
        $orgs = app(OrgRoles::class);

        /** @var int|string $current */
        $current = $this->current;

        $user = $orgs->userColumn();
        $workspace = $orgs->workspaceColumn();

        return $orgs->rows(Tenant::id())
            ->whereIn($workspace, $this->reach->keysBeneath($current))
            ->whereIn($user, $orgs->rows(Tenant::id())->whereIn($workspace, $this->reach->keysAbove($parent))->select($user))
            ->exists();
    }
}
