<?php 

namespace App\Observers;

use App\Models\Contact;
use App\Repositories\CallRepository;

class ContactObserver
{
    public function saved(Contact $contact): void
    {
        if ($contact->wasRecentlyCreated || $contact->wasChanged('phone')) {
            app(CallRepository::class)->linkCallsToContact($contact);
        }
    }
}