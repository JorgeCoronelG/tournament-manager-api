<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\AccountDeletionServiceInterface;
use App\Core\BaseApiController;
use App\Http\Requests\Auth\DeleteAccountRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AccountDeletionController extends BaseApiController
{
    public function __construct(protected AccountDeletionServiceInterface $accountDeletionService) {}

    public function preview(int $id): JsonResponse
    {
        return $this->successResponse($this->accountDeletionService->preview($id), Response::HTTP_OK);
    }

    public function destroy(int $id): Response
    {
        $this->accountDeletionService->deleteByAdmin($id);

        return $this->noContentResponse();
    }

    public function destroyOwn(DeleteAccountRequest $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $this->accountDeletionService->deleteOwn($user, $request->password());

        return $this->noContentResponse();
    }
}
