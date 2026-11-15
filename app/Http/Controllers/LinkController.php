<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateLink;
use App\Actions\DeleteLink;
use App\Actions\UpdateLink;
use App\Http\Requests\StoreLinkRequest;
use App\Http\Requests\UpdateLinkRequest;
use App\Http\Resources\LinkResource;
use App\Models\Link;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class LinkController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Link::class);

        // Policy says "may list"; visibleTo decides "which rows".
        $links = Link::query()
            ->visibleTo($request->user())
            ->withCount('clicks')
            ->latest()
            ->paginate();

        return LinkResource::collection($links);
    }

    public function store(StoreLinkRequest $request, CreateLink $createLink): JsonResponse
    {
        Gate::authorize('create', Link::class);

        $link = $createLink->handle(
            $request->user(),
            $request->validated('original_url'),
            $request->validated('alias'),
            $request->date('expires_at'),
        );

        return LinkResource::make($link)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Link $link): LinkResource
    {
        Gate::authorize('view', $link);

        return LinkResource::make($link->loadCount('clicks'));
    }

    public function update(UpdateLinkRequest $request, Link $link, UpdateLink $updateLink): LinkResource
    {
        Gate::authorize('update', $link);

        return LinkResource::make($updateLink->handle($link, $request->changes()));
    }

    public function destroy(Link $link, DeleteLink $deleteLink): Response
    {
        Gate::authorize('delete', $link);

        $deleteLink->handle($link);

        return response()->noContent();
    }
}
