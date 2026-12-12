<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Rupirate\Embassy\Facades\Negotiate;

class CustomerController extends Controller
{
    public function show(Customer $customer)
    {
        // Authorize first, then pass only the data this user may see.
        $this->authorize('view', $customer);

        $data = [
            'customer' => $customer->only('id', 'name', 'balance'),
            'invoices' => $customer->invoices()
                ->latest()->limit(10)
                ->get(['number', 'amount', 'status']),
        ];

        Negotiate::provide($data); // used by embassy.page for agent/JSON negotiation

        return Inertia::render('Customers/Show', $data);
        // Human  -> normal Inertia response
        // AI UA  -> plain agent HTML with a signed-token payment form
        // .md / Accept: text/markdown -> agent markdown + [Action] block
    }

    public function storePayment(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'method' => ['required', 'in:cash,bank'],
        ]);

        // App-level duplicate check: a one-time token stops replay of one
        // form, not a second payment from a freshly loaded form.
        $customer->payments()->create($validated);

        return redirect()
            ->route('customers.show', $customer)
            ->with('success', 'Payment recorded.');
        // Human: normal redirect. Agent (valid _embassy_token):
        // middleware converts to 200 + Location + next-page link.
        // Validation failure: agent gets 422 + fresh token, claim kept.
    }
}
