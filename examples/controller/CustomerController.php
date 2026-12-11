<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Rupirate\Negotiate\Facades\Negotiate;

class CustomerController extends Controller
{
    public function show(Customer $customer)
    {
        // Authorize first, then pass only the data this user may see.
        // Visitor detection chooses the output format only — a request
        // claiming to be an AI bot gets the same authorization as any
        // other request from the same session. No bot logic here.
        $this->authorize('view', $customer);

        return Negotiate::page('customers.show', [
            'customer' => $customer->only('id', 'name', 'balance'),
            'invoices' => $customer->invoices()
                ->latest()->limit(10)
                ->get(['number', 'amount', 'status']),
        ]);
        // Human  -> Inertia 'Customers/Show' with `negotiate` props + raw data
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
        // Human: normal redirect. Agent (valid _negotiate_token):
        // middleware converts to 200 + Location + next-page link.
        // Validation failure: agent gets 422 + fresh token, claim kept.
    }
}
