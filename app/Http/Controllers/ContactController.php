<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListContactsRequest;
use App\Http\Requests\StoreContactRequest;
use App\Http\Requests\UpdateContactRequest;
use App\Models\Contact;
use App\Repositories\ContactRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function __construct(private ContactRepository $contacts) {}

    /** GET /api/contacts and /api/employee/contacts */
    public function index(ListContactsRequest $request): JsonResponse
    {
        return response()->json(
            $this->contacts->paginate($request->user(), $request->validated())
        );
    }

    /** POST /api/contacts and /api/employee/contacts */
    public function store(StoreContactRequest $request): JsonResponse
    {
        $contact = $this->contacts->create($request->user(), $request->validated());

        return response()->json($contact, 201);
    }

    /** GET /api/contacts/{contact} */
    public function show(Request $request, Contact $contact): JsonResponse
    {
        return response()->json($this->visibleOrFail($request, $contact));
    }

    /** PATCH /api/contacts/{contact} */
    public function update(UpdateContactRequest $request, Contact $contact): JsonResponse
    {
        $contact = $this->visibleOrFail($request, $contact);

        return response()->json(
            $this->contacts->update($request->user(), $contact, $request->validated())
        );
    }

    /** DELETE /api/contacts/{contact} (admin only) */
    public function destroy(Request $request, Contact $contact): JsonResponse
    {
        abort_unless($request->user()->is_admin, 403, 'Only an administrator can delete contacts.');

        $this->contacts->delete($contact);

        return response()->json(['message' => 'Contact deleted.']);
    }

    /** GET /api/contacts/{contact}/calls */
    public function calls(Request $request, Contact $contact): JsonResponse
    {
        $contact = $this->visibleOrFail($request, $contact);

        return response()->json($this->contacts->calls($contact, $request->user()));
    }

    /** GET /api/contacts/lookup?phone=... : used to prefill the dialer */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);

        $contact = $this->contacts->findByPhone($request->query('phone'));
        $visible = $contact ? $this->contacts->findVisible($request->user(), $contact) : null;

        return response()->json(['contact' => $visible]);
    }

    private function visibleOrFail(Request $request, Contact $contact): Contact
    {
        $found = $this->contacts->findVisible($request->user(), $contact);

        abort_unless($found, 404);

        return $found;
    }
}