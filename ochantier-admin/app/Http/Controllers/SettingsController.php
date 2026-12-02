<?php

namespace App\Http\Controllers;

use App\Support\Api\AdminApi;
use App\Support\Api\AdminUser;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Paramètres, lus dans l’API (api/v1/admin/settings) : seuls les réglages que le code applique réellement.
 */
class SettingsController extends Controller
{
    public function __construct(private AdminApi $api) {}

    public function index(Request $request): Response
    {
        $d = $this->api->get('settings')->json('data');
        $user = $request->user();
        $allowed = fn (string $permission): bool => $user instanceof AdminUser && $user->hasPermission($permission);
        $date = fn (array $row): array => [...$row, 'effective_from' => $this->moment($row['effective_from']), 'effective_to' => $this->moment($row['effective_to'])];

        return Inertia::render('Settings/Index', [
            'groups' => $d['groups'],
            'pricing' => ['current' => $d['pricing']['current'], 'pending' => array_map($date, $d['pricing']['pending']), 'history' => array_map($date, $d['pricing']['history'])],
            'commission' => $this->commission($d['commercial_commission'] ?? null, $date),
            'matching' => $d['matching'],
            'trades' => $d['trades'],
            'integrations' => ['runtime' => $d['integrations']['runtime'], 'providers' => array_map(fn (array $p): array => [...$p, 'last_tested_at' => $this->moment($p['last_tested_at'])], $d['integrations']['providers'])],
            'history' => array_map(fn (array $h): array => [...$h, 'date' => $this->moment($h['date'])], $d['history']),
            'can' => ['update' => $allowed('settings.update'), 'approve' => $allowed('settings.approve'), 'admins' => $allowed('admins.read'), 'audit' => $allowed('audit.read')],
            'adminId' => $user instanceof AdminUser ? $user->getAuthIdentifier() : null,
        ]);
    }

    public function saveValue(Request $request): RedirectResponse
    {
        return $this->act(fn () => $this->api->post('settings/values', $request->only('key', 'value', 'reason')));
    }

    public function saveMatching(Request $request): RedirectResponse
    {
        $weights = [];

        foreach ($request->all() as $key => $value) {
            if (str_starts_with($key, 'weight_')) {
                $weights[substr($key, 7)] = (int) $value;
            }
        }

        return $this->act(fn () => $this->api->post('settings/matching', [...$request->only('radius', 'radius_max', 'tolerance_max', 'reason'), 'weights' => $weights]));
    }

    public function proposeRate(Request $request): RedirectResponse
    {
        return $this->act(fn () => $this->api->post('settings/rates', $request->only('code', 'value', 'effective_from', 'reason')));
    }

    public function approveRate(string $rate): RedirectResponse
    {
        return $this->act(fn () => $this->api->post("settings/rates/{$rate}/approve"));
    }

    public function refuseRate(Request $request, string $rate): RedirectResponse
    {
        return $this->act(fn () => $this->api->post("settings/rates/{$rate}/refuse", $request->only('reason')));
    }

    /**
     * Commission du commercial par ouvrier validé : montant en FCFA (espaces de milliers acceptés).
     */
    public function proposeCommission(Request $request): RedirectResponse
    {
        $amount = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $request->input('amount', ''));

        return $this->act(fn () => $this->api->post('settings/commercial-commission', [...$request->only('effective_from', 'reason'), 'amount' => $amount]));
    }

    public function approveCommission(string $rule): RedirectResponse
    {
        return $this->act(fn () => $this->api->post("settings/commercial-commission/{$rule}/approve"));
    }

    public function refuseCommission(Request $request, string $rule): RedirectResponse
    {
        return $this->act(fn () => $this->api->post("settings/commercial-commission/{$rule}/refuse", $request->only('reason')));
    }

    public function storeTrade(Request $request): RedirectResponse
    {
        return $this->act(fn () => $this->api->post('settings/trades', $this->trade($request)));
    }

    public function updateTrade(Request $request, string $trade): RedirectResponse
    {
        return $this->act(fn () => $this->api->patch("settings/trades/{$trade}", $this->trade($request)));
    }

    public function toggleTrade(string $trade): RedirectResponse
    {
        return $this->act(fn () => $this->api->post("settings/trades/{$trade}/toggle"));
    }

    /**
     * Les anciennes sections renvoient vers la page unique des paramètres.
     */
    public function legacy(): RedirectResponse
    {
        Inertia::flash('toast', 'Cette section a été remplacée : voici les paramètres.');

        return to_route('settings.index');
    }

    /**
     * Un refus métier s’affiche en message ; une erreur de champ reste sous le champ du formulaire.
     */
    private function act(callable $call): RedirectResponse
    {
        try {
            $response = $call();
        } catch (ValidationException $e) {
            $refusal = array_intersect_key($e->errors(), array_flip(['pricing', 'api']));

            if ($refusal === []) {
                throw $e;
            }

            Inertia::flash('toastError', collect($refusal)->flatten()->first());

            return back();
        }

        Inertia::flash('toast', $response->json('message'));

        return back();
    }

    /**
     * @param  array{current: int|null, pending: list<array<string, mixed>>, history: list<array<string, mixed>>}|null  $commission
     * @return array{current: int|null, pending: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    private function commission(?array $commission, callable $date): array
    {
        return [
            'current' => $commission['current'] ?? null,
            'pending' => array_map($date, $commission['pending'] ?? []),
            'history' => array_map($date, $commission['history'] ?? []),
        ];
    }

    private function moment(?string $date): ?string
    {
        return $date ? Carbon::parse($date)->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : null;
    }

    /**
     * Métier : libellé et tarif de référence (vide pour le retirer ; espaces de milliers acceptés).
     *
     * @return array{label: mixed, reference_rate: string|null}
     */
    private function trade(Request $request): array
    {
        $rate = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $request->input('reference_rate', ''));

        return ['label' => $request->input('label'), 'reference_rate' => $rate === '' ? null : $rate];
    }
}
