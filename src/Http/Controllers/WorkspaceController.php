<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Controllers;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\Routing\Controller;
use Ipsocode\Acl\Http\Requests\WorkspaceRequest;
use Ipsocode\Acl\Http\Resources\ReachResource;
use Ipsocode\Acl\Http\Resources\WorkspaceResource;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Workspaces\Reach;
use Ipsocode\Acl\Workspaces\UserReach;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceController extends Controller
{
    public function __construct(protected Reach $reach)
    {
    }

    public function index(Request $request): Response
    {
        $query = $this->workspaces();

        if ($request->string('under')->isNotEmpty()) {
            Workspaces::whereBeneath($query, $request->string('under')->toString(), '_under');
        }

        if ($request->query('kind') !== null) {
            $query->where($query->qualifyColumn('kind'), $request->query('kind'));
        }

        return WorkspaceResource::collection($query->orderBy($query->qualifyColumn('name'))->get())->response();
    }

    public function store(WorkspaceRequest $request): Response
    {
        $workspace = Workspaces::query()->create($request->validated());

        return (new WorkspaceResource($workspace))->response()->setStatusCode(201);
    }

    public function show(int|string $aclWorkspace): Response
    {
        /** @var AclWorkspace $workspace */
        $workspace = $this->workspaces()->findOrFail($aclWorkspace);

        return (new WorkspaceResource($workspace))->additional(['ancestors' => $this->reach->ancestorsOf($workspace->getKey())])->response();
    }

    public function update(WorkspaceRequest $request, int|string $aclWorkspace): Response
    {
        $workspace = $this->workspaces()->findOrFail($aclWorkspace);
        $workspace->update($request->validated());

        return (new WorkspaceResource($workspace))->response();
    }

    public function destroy(int|string $aclWorkspace): Response
    {
        /** @var AclWorkspace $workspace */
        $workspace = $this->workspaces()->findOrFail($aclWorkspace);

        abort_if($workspace->isRoot(), 422, 'The root workspace cannot be deleted.');
        abort_if($workspace->children()->exists(), 409, 'The workspace has workspaces beneath it.');

        $workspace->delete();

        return response()->noContent();
    }

    public function reach(Request $request, UserReach $reach): Response
    {
        /** @var Model $user */
        $user = $request->user();

        return (new ReachResource($reach->for($user)))->response();
    }

    /**
     * Get the workspaces of the tenant beneath the one the request acts in.
     *
     * @return QueryBuilder<Model>
     */
    protected function workspaces(): QueryBuilder
    {
        return $this->reach->within();
    }
}
