<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Requests;

use Closure;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Http\FormRequest;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;

class TeamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $tenant = Tenant::id();
        $column = Teams::tenantColumn();
        /** @var null|string $current */
        $current = $this->route('team');

        $rules = [
            'name' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) use ($column, $tenant, $current): void {
                /** @var Builder<Model> $teams */
                $teams = Teams::query();

                $taken = $teams->withoutGlobalScope(Teams::TENANT_SCOPE)
                    ->where('name', $value)
                    ->when($column, fn ($query, string $name) => $query->where($name, $tenant))
                    ->when($current !== null, fn ($query) => $query->whereKeyNot($current))
                    ->exists();

                if ($taken) {
                    $fail('The name has already been taken.');
                }
            }],
            'meta' => ['sometimes', 'nullable', 'array'],
        ];

        $rules[Config::teamsInheritKey()] = ['sometimes', 'nullable', function (string $attribute, mixed $value, Closure $fail) use ($column, $tenant, $current): void {
            $query = Teams::query()->whereKey($value);
            if ($column !== null) {
                $query->where($column, $tenant);
            }

            if (! $query->exists()) {
                $fail('The inherited team does not exist in the tenant.');

                return;
            }

            $inherited = $query->first();
            $seen = [];

            for (; $inherited !== null && ! isset($seen[$inherited->getKey()]); $inherited = $inherited->inheritedTeam()) {
                $seen[$inherited->getKey()] = true;

                if ($current !== null && (string) $inherited->getKey() === (string) $current) {
                    $fail('A team cannot inherit itself, directly or through the teams it inherits.');

                    return;
                }
            }
        }];

        return $rules;
    }
}
