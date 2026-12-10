@php
    $content = [
        'success' => ['title' => 'Paiement reçu', 'text' => 'Merci ! Votre paiement est bien enregistré. Revenez dans l’application O’CHANTIER pour voir la suite.', 'color' => '#1E7A46', 'bg' => '#E4F4EA', 'icon' => '✓'],
        'pending' => ['title' => 'Paiement en cours de confirmation', 'text' => 'Votre opérateur nous transmet le résultat. Revenez dans l’application O’CHANTIER : le paiement y apparaîtra dès qu’il sera confirmé, en général en moins d’une minute.', 'color' => '#B7791F', 'bg' => '#FFF1D6', 'icon' => '…'],
        'error' => ['title' => 'Paiement non abouti', 'text' => 'Aucun montant n’a été validé pour ce paiement. Revenez dans l’application O’CHANTIER pour réessayer, avec le même moyen de paiement ou un autre.', 'color' => '#B42318', 'bg' => '#FDE7E6', 'icon' => '✕'],
    ][$state];
@endphp
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $content['title'] }} · O’CHANTIER</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#F8FAF9;color:#1A2B22;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;line-height:1.5}
        main{width:100%;max-width:420px;background:#fff;border-radius:16px;padding:32px 24px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.08)}
        .brand{font-weight:800;letter-spacing:.04em;color:#1E7A46;margin:0 0 24px}
        .brand span{color:#E3A21A}
        .icon{width:64px;height:64px;margin:0 auto 16px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:30px;font-weight:700;color:{{ $content['color'] }};background:{{ $content['bg'] }}}
        h1{font-size:1.35rem;margin:0 0 8px}
        p{margin:0 0 16px;color:#4A5A51}
        .ref{font-size:.85rem;color:#6B7B72}
        .hint{font-size:.85rem;color:#6B7B72;margin:0}
    </style>
</head>
<body>
<main>
    <p class="brand">O’<span>CHANTIER</span></p>
    <div class="icon" aria-hidden="true">{{ $content['icon'] }}</div>
    <h1>{{ $content['title'] }}</h1>
    <p>{{ $content['text'] }}</p>
    @if ($reference)
        <p class="ref">Référence : {{ $reference }}</p>
    @endif
    <p class="hint">Vous pouvez fermer cette page.</p>
</main>
</body>
</html>
