<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Package;
use App\Models\Purchase;
use App\Models\GatewaySetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PaymentController extends Controller
{
    public function checkout(Organization $organization, Package $package)
    {
        abort_unless($organization->status === 'active' && $package->active, 422, 'This organization or package is inactive.');
        $secret = GatewaySetting::where('gateway', 'stripe')->value('secret_key')
            ?: config('services.stripe.secret');
        abort_unless($secret, 503, 'Stripe test mode is not configured.');

        $response = Http::asForm()->withBasicAuth($secret, '')->post('https://api.stripe.com/v1/checkout/sessions', [
            'mode' => 'payment',
            'success_url' => url('/?payment=success'),
            'cancel_url' => url('/?payment=cancelled'),
            'line_items[0][price_data][currency]' => 'usd',
            'line_items[0][price_data][unit_amount]' => (int) round($package->price * 100),
            'line_items[0][price_data][product_data][name]' => $package->name,
            'line_items[0][quantity]' => 1,
            'metadata[organization_id]' => $organization->id,
            'metadata[package_id]' => $package->id,
        ]);
        $response->throw();
        $session = $response->json();

        Purchase::create([
            'organization_id' => $organization->id,
            'package_id' => $package->id,
            'checkout_session_id' => $session['id'],
            'amount' => $package->price,
            'credits' => $package->credits,
        ]);

        return response()->json(['checkout_url' => $session['url']]);
    }

    public function webhook(Request $request)
    {
        $raw = $request->getContent();
        $secret = GatewaySetting::where('gateway', 'stripe')->value('webhook_secret')
            ?: config('services.stripe.webhook_secret');
        if (! $secret || ! $this->signatureIsValid($request->header('Stripe-Signature', ''), $raw, $secret)) {
            return response()->json(['message' => 'Invalid Stripe signature.'], 400);
        }

        $event = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (($event['type'] ?? null) !== 'checkout.session.completed') {
            return response()->json(['received' => true]);
        }

        DB::transaction(function () use ($event) {
            $inserted = DB::table('stripe_events')->insertOrIgnore([
                'event_id' => $event['id'],
                'event_type' => $event['type'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return;
            }

            $sessionData = $event['data']['object'] ?? [];
            if (($sessionData['payment_status'] ?? null) !== 'paid') {
                return;
            }
            $sessionId = $sessionData['id'] ?? null;
            $purchase = Purchase::where('checkout_session_id', $sessionId)->lockForUpdate()->first();
            if (! $purchase) {
                abort(404, 'Purchase session was not found.');
            }
            $package = Package::findOrFail($purchase->package_id);
            abort_unless(
                (int) ($sessionData['amount_total'] ?? 0) === (int) round($package->price * 100)
                && ($sessionData['currency'] ?? null) === 'usd',
                422,
                'The completed Stripe session does not match the purchase.',
            );
            abort_unless(
                (int) ($sessionData['metadata']['organization_id'] ?? 0) === $purchase->organization_id
                && (int) ($sessionData['metadata']['package_id'] ?? 0) === $purchase->package_id,
                422,
                'The Stripe session metadata does not match the purchase.',
            );
            $organization = Organization::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            if ($purchase->status !== 'paid') {
                $purchase->update([
                    'status' => 'paid',
                    'payment_intent_id' => $event['data']['object']['payment_intent'] ?? null,
                ]);
                $organization->increment('wallet_balance', $purchase->credits);
            }
        });

        return response()->json(['received' => true]);
    }

    private function signatureIsValid(string $header, string $payload, string $secret): bool
    {
        $parts = collect(explode(',', $header))->mapWithKeys(function ($part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, null);
            return [$key => $value];
        });
        $timestamp = $parts->get('t');
        $signature = $parts->get('v1');
        if (! $timestamp || ! $signature || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$payload, $secret), $signature);
    }
}
