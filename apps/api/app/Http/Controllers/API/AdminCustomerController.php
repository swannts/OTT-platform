<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminCustomerServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Customers\AddCustomerNoteRequest;
use App\Http\Requests\API\Customers\ListCustomersRequest;
use App\Http\Requests\API\Customers\SendCustomerPasswordResetRequest;
use App\Http\Requests\API\Customers\SetCustomerStatusRequest;
use App\Http\Requests\API\Customers\UpdateCustomerRequest;
use App\Http\Requests\API\Customers\ViewCustomerRequest;
use Illuminate\Http\JsonResponse;

final class AdminCustomerController extends Controller
{
    public function __construct(
        private readonly AdminCustomerServiceInterface $service,
    ) {
    }

    public function index(ListCustomersRequest $request): JsonResponse
    {
        return response()->json($this->service->index($request->validated()));
    }

    public function show(ViewCustomerRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->service->show($request->user(), $customer)]);
    }

    public function update(UpdateCustomerRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->service->update($request->user(), $customer, $request->validated())]);
    }

    public function setStatus(SetCustomerStatusRequest $request, int $customer): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->service->setStatus($request->user(), $customer, $data['status'], $data['reason'])]);
    }

    public function sendPasswordReset(SendCustomerPasswordResetRequest $request, int $customer): JsonResponse
    {
        $this->service->sendPasswordReset($request->user(), $customer, $request->validated('reason'));

        return response()->json(['message' => 'If the account can receive password reset messages, instructions have been sent.']);
    }

    public function notes(ViewCustomerRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->service->notes($customer)]);
    }

    public function addNote(AddCustomerNoteRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->service->addNote($request->user(), $customer, $request->validated('note'))], 201);
    }
}
