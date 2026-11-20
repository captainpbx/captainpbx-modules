<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Http;

use CaptainPbx\Modules\Directory\Module;
use CaptainPbx\Modules\Directory\Service\DirectoryContactService;
use CaptainPbx\Modules\Directory\Service\DirectoryFavoritesService;
use CaptainPbx\Modules\Directory\Service\DirectoryListService;
use CaptainPbx\Modules\Directory\Service\PresenceService;
use CaptainPbx\CaptainCore\Security\CsrfTokenManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class DirectoryController
{
    public function __construct(
        private readonly DirectoryContactService $contacts,
        private readonly DirectoryListService $lists,
        private readonly DirectoryFavoritesService $favorites,
        private readonly PresenceService $presence,
        private readonly CsrfTokenManager $csrf,
    ) {
    }

    #[Route('/api/v1/directory/teams', name: 'captain_directory_teams', methods: ['GET'])]
    public function teams(): JsonResponse
    {
        return new JsonResponse(['teams' => $this->contacts->teamsCatalog()]);
    }

    #[Route('/api/v1/directory/contacts', name: 'captain_directory_contacts_search', methods: ['GET'])]
    public function searchContacts(Request $request): JsonResponse
    {
        $limit = $request->query->get('limit');
        $page = $this->contacts->search(
            $request->query->get('q'),
            $request->query->get('cursor'),
            is_numeric($limit) ? (int) $limit : null,
            $request->query->get('kind'),
            $request->query->get('team_id'),
        );

        return new JsonResponse($page);
    }

    #[Route('/api/v1/directory/contacts', name: 'captain_directory_contacts_create', methods: ['POST'])]
    public function createContact(Request $request): JsonResponse
    {
        return new JsonResponse([
            'contact' => $this->contacts->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/directory/contacts/{ref}', name: 'captain_directory_contacts_get', methods: ['GET'], requirements: ['ref' => '.+'])]
    public function getContact(string $ref): JsonResponse
    {
        return new JsonResponse(['contact' => $this->contacts->get($ref)]);
    }

    #[Route('/api/v1/directory/contacts/{ref}', name: 'captain_directory_contacts_update', methods: ['PATCH'], requirements: ['ref' => '.+'])]
    public function updateContact(string $ref, Request $request): JsonResponse
    {
        return new JsonResponse([
            'contact' => $this->contacts->update($ref, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/contacts/{ref}', name: 'captain_directory_contacts_delete', methods: ['DELETE'], requirements: ['ref' => '.+'])]
    public function deleteContact(string $ref): JsonResponse
    {
        $this->contacts->delete($ref);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/directory/lists', name: 'captain_directory_lists', methods: ['GET'])]
    public function lists(): JsonResponse
    {
        return new JsonResponse(['lists' => $this->lists->listLists(), 'caps' => Module::publicCaps()]);
    }

    #[Route('/api/v1/directory/lists', name: 'captain_directory_lists_create', methods: ['POST'])]
    public function createList(Request $request): JsonResponse
    {
        return new JsonResponse([
            'list' => $this->lists->create($request->toArray()),
            'csrf' => $this->csrf->token(),
        ], 201);
    }

    #[Route('/api/v1/directory/lists/{id}', name: 'captain_directory_lists_get', methods: ['GET'])]
    public function getList(string $id): JsonResponse
    {
        return new JsonResponse(['list' => $this->lists->get($id)]);
    }

    #[Route('/api/v1/directory/lists/{id}', name: 'captain_directory_lists_update', methods: ['PATCH'])]
    public function updateList(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'list' => $this->lists->update($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/lists/{id}', name: 'captain_directory_lists_delete', methods: ['DELETE'])]
    public function deleteList(string $id): JsonResponse
    {
        $this->lists->delete($id);

        return new JsonResponse(['ok' => true, 'csrf' => $this->csrf->token()]);
    }

    #[Route('/api/v1/directory/lists/{id}/members', name: 'captain_directory_lists_members', methods: ['GET'])]
    public function listMembers(string $id, Request $request): JsonResponse
    {
        $limit = $request->query->get('limit');

        return new JsonResponse($this->lists->members(
            $id,
            $request->query->get('cursor'),
            is_numeric($limit) ? (int) $limit : null,
        ));
    }

    #[Route('/api/v1/directory/lists/{id}/members', name: 'captain_directory_lists_members_add', methods: ['POST'])]
    public function addMembers(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'list' => $this->lists->addMembers($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/lists/{id}/members/{memberId}', name: 'captain_directory_lists_members_remove', methods: ['DELETE'])]
    public function removeMember(string $id, string $memberId): JsonResponse
    {
        return new JsonResponse([
            'list' => $this->lists->removeMember($id, $memberId),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/lists/{id}/acl', name: 'captain_directory_lists_acl', methods: ['PUT'])]
    public function setAcl(string $id, Request $request): JsonResponse
    {
        return new JsonResponse([
            'list' => $this->lists->setAcl($id, $request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/favorites', name: 'captain_directory_favorites', methods: ['GET'])]
    public function favorites(): JsonResponse
    {
        return new JsonResponse($this->presence->enrichFavorites($this->favorites->list()));
    }

    #[Route('/api/v1/directory/favorites', name: 'captain_directory_favorites_add', methods: ['POST'])]
    public function addFavorites(Request $request): JsonResponse
    {
        return new JsonResponse([
            ...$this->favorites->add($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/favorites/order', name: 'captain_directory_favorites_order', methods: ['PUT'])]
    public function reorderFavorites(Request $request): JsonResponse
    {
        return new JsonResponse([
            ...$this->favorites->reorder($request->toArray()),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/favorites/{ref}', name: 'captain_directory_favorites_remove', methods: ['DELETE'], requirements: ['ref' => '.+'])]
    public function removeFavorite(string $ref): JsonResponse
    {
        return new JsonResponse([
            ...$this->favorites->remove($ref),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/favorites/from-team/{teamId}', name: 'captain_directory_favorites_from_team', methods: ['POST'], requirements: ['teamId' => '[0-9A-HJKMNP-TV-Z]{26}'], priority: 20)]
    public function addFromTeam(string $teamId): JsonResponse
    {
        return new JsonResponse([
            ...$this->favorites->addFromTeam($teamId),
            'csrf' => $this->csrf->token(),
        ]);
    }

    #[Route('/api/v1/directory/favorites/copy-template/{listId}', name: 'captain_directory_favorites_copy_template', methods: ['POST'])]
    public function copyTemplate(string $listId): JsonResponse
    {
        return new JsonResponse([
            ...$this->favorites->copyFromTemplate($listId),
            'csrf' => $this->csrf->token(),
        ]);
    }
}
