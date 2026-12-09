<?php

namespace App\Http\Controllers\API;

use App\Contracts\Services\AdminSupportServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\Support\AddSupportTicketNoteRequest;
use App\Http\Requests\API\Support\CreateSupportTicketRequest;
use App\Http\Requests\API\Support\EscalateBreachedSlaRequest;
use App\Http\Requests\API\Support\EscalateSupportTicketRequest;
use App\Http\Requests\API\Support\ListSupportAssigneesRequest;
use App\Http\Requests\API\Support\ListSupportCustomerDevicesRequest;
use App\Http\Requests\API\Support\ListSupportCustomerPaymentsRequest;
use App\Http\Requests\API\Support\ListSupportCustomerPlaybackRequest;
use App\Http\Requests\API\Support\ListSupportTicketsRequest;
use App\Http\Requests\API\Support\LogSupportFirstResponseRequest;
use App\Http\Requests\API\Support\QuarantineSupportAttachmentRequest;
use App\Http\Requests\API\Support\ReplySupportTicketRequest;
use App\Http\Requests\API\Support\RevokeSupportSessionRequest;
use App\Http\Requests\API\Support\SaveSupportSlaPolicyRequest;
use App\Http\Requests\API\Support\SearchSupportCustomersRequest;
use App\Http\Requests\API\Support\ShowSupportCustomerRequest;
use App\Http\Requests\API\Support\ShowSupportTicketRequest;
use App\Http\Requests\API\Support\SubmitSupportSurveyRequest;
use App\Http\Requests\API\Support\SupportOverviewRequest;
use App\Http\Requests\API\Support\SupportSlaPoliciesRequest;
use App\Http\Requests\API\Support\UpdateSupportTicketRequest;
use App\Http\Requests\API\Support\UploadSupportAttachmentRequest;
use App\Http\Resources\API\Support\SupportCustomerSummaryResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminSupportController extends Controller
{
    public function __construct(
        private readonly AdminSupportServiceInterface $support,
    ) {}

    public function overview(SupportOverviewRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->support->overview()]);
    }

    public function slaPolicies(SupportSlaPoliciesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->support->slaPolicies()]);
    }

    public function saveSlaPolicy(SaveSupportSlaPolicyRequest $request, string $category, string $priority): JsonResponse
    {
        return response()->json([
            'data' => $this->support->saveSlaPolicy($request->user(), $category, $priority, $request->validated()),
        ]);
    }

    public function customers(SearchSupportCustomersRequest $request): JsonResponse
    {
        $data = $request->validated();
        $customers = $this->support->searchCustomers($request->user(), $data['search'], (int) ($data['per_page'] ?? 25));
        $customers->getCollection()->transform(fn (User $user): array => (new SupportCustomerSummaryResource($user))->resolve($request));

        return response()->json($customers);
    }

    public function customer(ShowSupportCustomerRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->support->showCustomer($request->user(), $customer)]);
    }

    public function payments(ListSupportCustomerPaymentsRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->support->customerPayments($request->user(), $customer)]);
    }

    public function devices(ListSupportCustomerDevicesRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->support->customerDevices($request->user(), $customer)]);
    }

    public function playback(ListSupportCustomerPlaybackRequest $request, int $customer): JsonResponse
    {
        return response()->json(['data' => $this->support->customerPlayback($request->user(), $customer)]);
    }

    public function revokePlaybackSession(RevokeSupportSessionRequest $request, int $customer, int $session): JsonResponse
    {
        return response()->json(['data' => $this->support->revokePlaybackSession($request->user(), $customer, $session)]);
    }

    public function tickets(ListSupportTicketsRequest $request): JsonResponse
    {
        return response()->json($this->support->listTickets($request->validated()));
    }

    public function assignees(ListSupportAssigneesRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->support->listAssignees()]);
    }

    public function createTicket(CreateSupportTicketRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->support->createTicket($request->user(), $request->validated()),
        ], 201);
    }

    public function showTicket(ShowSupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json(['data' => $this->support->showTicket($request->user(), $ticket)]);
    }

    public function updateTicket(UpdateSupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->updateTicket($request->user(), $ticket, $request->validated()),
        ]);
    }

    public function addNote(AddSupportTicketNoteRequest $request, int $ticket): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->support->addNote($request->user(), $ticket, $data['note']),
        ], 201);
    }

    public function logFirstResponse(LogSupportFirstResponseRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->logFirstResponse($request->user(), $ticket, $request->validated()),
        ]);
    }

    public function escalate(EscalateSupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->escalateTicket($request->user(), $ticket, $request->validated()),
        ]);
    }

    public function revokeDeviceSession(RevokeSupportSessionRequest $request, int $customer, int $device): JsonResponse
    {
        return response()->json([
            'data' => $this->support->revokeDeviceSession($request->user(), $customer, $device),
        ]);
    }

    public function reply(ReplySupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->replyToCustomer($request->user(), $ticket, (string) $request->validated('message')),
        ], 201);
    }

    public function attachments(ShowSupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->listAttachments($ticket),
        ]);
    }

    public function uploadAttachment(UploadSupportAttachmentRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->uploadAttachment($request->user(), $ticket, $request->file('file')),
        ], 201);
    }

    public function downloadAttachment(ShowSupportTicketRequest $request, int $ticket, string $attachment): StreamedResponse
    {
        return $this->support->downloadAttachment($ticket, $attachment);
    }

    public function quarantineAttachment(QuarantineSupportAttachmentRequest $request, int $ticket, string $attachment): JsonResponse
    {
        return response()->json([
            'data' => $this->support->quarantineAttachment($request->user(), $ticket, $attachment, (string) $request->validated('reason')),
        ]);
    }

    public function submitSurvey(SubmitSupportSurveyRequest $request, int $ticket): JsonResponse
    {
        $data = $request->validated();

        return response()->json([
            'data' => $this->support->submitSurvey($request->user(), $ticket, (int) $data['rating'], $data['feedback'] ?? null),
        ]);
    }

    public function survey(ShowSupportTicketRequest $request, int $ticket): JsonResponse
    {
        return response()->json([
            'data' => $this->support->getSurvey($ticket),
        ]);
    }

    public function escalateBreachedSla(EscalateBreachedSlaRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->support->escalateBreachedSlaTickets($request->user(), (int) ($request->validated('limit') ?? 100)),
        ]);
    }
}
