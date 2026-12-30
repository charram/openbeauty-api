<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Factory;

/** Real providers only. The runner persists confirmed receipts after each target. */
final class AccountErasureExternal
{
    private mixed $firebase = null;

    private function auth(): mixed
    {
        if ($this->firebase !== null) return $this->firebase;
        $credentials = config('services.firebase.credentials');
        abort_unless(is_string($credentials) && is_file($credentials), 503, 'firebase_credentials_unavailable');
        return $this->firebase = (new Factory())->withServiceAccount($credentials)->createAuth();
    }

    public function preflight(object $user, array $targets): void
    {
        foreach ($targets as $target) {
            if ($target['kind'] === 'firebase') $this->firebaseOwned($user, $target['uid']);
            elseif ($target['kind'] === 'saved_card') $this->cardOwned($user, $target);
            elseif ($target['kind'] === 'avatar') {
                $plan = (new AccountErasureMedia())->avatar($user);
                abort_unless($plan['blockers'] === [] && $plan['targets'] === [$target], 409, 'avatar_ownership_changed');
            } else abort(409, 'unsupported_external_target');
        }
    }

    private function firebaseOwned(object $user, string $uid): void
    {
        $links = (new AccountErasureIdentity())->linkedUids($user);
        abort_unless($links['blockers'] === [] && in_array($uid, $links['uids'], true), 409, 'firebase_identity_not_linked');
        try { $remote = $this->auth()->getUser($uid); }
        catch (UserNotFound) { return; }
        abort_unless($remote->uid === $uid, 409, 'firebase_identity_mismatch');
        if ($remote->phoneNumber) abort_if(DB::table('users')->where('phone', $remote->phoneNumber)->where('id', '<>', $user->id)->exists(), 409, 'shared_phone_identity');
        if ($remote->email) abort_if(DB::table('users')->whereRaw('lower(email) = ?', [strtolower($remote->email)])->where('id', '<>', $user->id)->exists(), 409, 'shared_email_identity');
    }

    private function omise(): mixed
    {
        abort_unless(GatewayPayments::ready('omise'), 503, 'payment_provider_unavailable');
        return Http::timeout(30)->connectTimeout(10)->withoutRedirecting()
            ->withBasicAuth(config('payment_gateway.omise_secret'), '')->acceptJson();
    }

    private function cardOwned(object $user, array $target): bool
    {
        $card = DB::table('customer_saved_cards')->where('id', $target['card_id'])->where('user_id', $user->id)->first();
        abort_unless($card && $card->mode === $target['mode'] && $card->mode === GatewayPayments::mode()
            && $card->provider_customer_id === $target['customer_id'] && $card->provider_card_id === $target['provider_card_id']
            && is_string($card->provider_customer_id) && preg_match('/\Acust_[A-Za-z0-9]+\z/D', $card->provider_customer_id), 409, 'saved_card_ownership_changed');
        abort_if(DB::table('payment_gateway_sessions')->where('saved_card_id', $card->id)->exists(), 409, 'saved_card_retention_review_required');
        abort_if(DB::table('customer_saved_cards')->where('provider_customer_id', $card->provider_customer_id)
            ->where('user_id', '<>', $user->id)->exists(), 409, 'shared_provider_customer');
        $response = $this->omise()->get('https://api.omise.co/customers/'.rawurlencode($card->provider_customer_id));
        if ($response->status() === 404) return false;
        abort_unless($response->successful() && is_array($response->json()), 502, 'saved_card_provider_unavailable');
        $remote = $response->json();
        CustomerSavedCards::metadata($remote, $card);
        $cards = $remote['cards']['data'] ?? null;
        abort_unless(is_array($cards) && count($cards) <= 1, 409, 'unexpected_provider_cards');
        if ($cards !== []) abort_unless(($cards[0]['id'] ?? null) === $card->provider_card_id, 409, 'saved_card_provider_mismatch');
        return true;
    }

    public function delete(object $user, array $target): void
    {
        if ($target['kind'] === 'avatar') { (new AccountErasureMedia())->deleteAvatar($user, $target); return; }
        if ($target['kind'] === 'firebase') {
            $uid = $target['uid'];
            $this->firebaseOwned($user, $uid);
            try {
                $this->auth()->revokeRefreshTokens($uid);
                $this->auth()->deleteUser($uid);
            } catch (UserNotFound) { /* A previous attempt may already have removed it. */ }
            try { $this->auth()->getUser($uid); }
            catch (UserNotFound) { return; }
            abort(502, 'firebase_deletion_not_confirmed');
        }
        abort_unless($target['kind'] === 'saved_card', 409, 'unsupported_external_target');
        if (!$this->cardOwned($user, $target)) return;
        $url = 'https://api.omise.co/customers/'.rawurlencode($target['customer_id']);
        $response = $this->omise()->delete($url);
        abort_unless($response->successful() && $response->json('deleted') === true
            && $response->json('id') === $target['customer_id'], 502, 'provider_deletion_not_confirmed');
        $check = $this->omise()->get($url);
        abort_unless($check->status() === 404 || ($check->successful() && $check->json('deleted') === true
            && $check->json('id') === $target['customer_id']), 502, 'provider_deletion_not_confirmed');
    }
}
