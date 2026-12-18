<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Upload documents — Fair Tax</title>
    <style>
        body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; background: #f4f6f8; color: #1f2933; margin: 0; padding: 24px 16px; }
        main { max-width: 460px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        h1 { font-size: 1.15rem; margin: 0 0 4px; }
        p.meta { color: #52606d; font-size: .9rem; margin: 0 0 20px; }
        label { display: block; font-weight: 600; font-size: .9rem; margin: 16px 0 6px; }
        input[type=file], textarea { width: 100%; box-sizing: border-box; font: inherit; }
        textarea { border: 1px solid #cbd2d9; border-radius: 8px; padding: 8px; min-height: 70px; }
        button { margin-top: 20px; width: 100%; padding: 12px; border: 0; border-radius: 8px; background: #2f5d8a; color: #fff; font-size: 1rem; font-weight: 600; }
        .ok { background: #e3f9e5; color: #1f5132; border-radius: 8px; padding: 12px; margin-bottom: 16px; font-size: .9rem; }
        .err { background: #ffe3e3; color: #8a1c1c; border-radius: 8px; padding: 12px; margin-bottom: 16px; font-size: .9rem; }
    </style>
</head>
<body>
<main>
    <h1>Upload documents</h1>
    <p class="meta">
        For {{ $client->name }}
        @if($type) · {{ ucwords(str_replace('_', ' ', $type)) }} @endif
        @if($year) · Tax year {{ $year }} @endif
        @if($period) · {{ $period }} @endif
    </p>

    @if($saved)
        <div class="ok">Received: {{ implode(', ', $saved) }}. You can add more below.</div>
    @endif
    @if($errors->any())
        <div class="err">{{ $errors->first() }}</div>
    @endif

    <form method="POST" enctype="multipart/form-data">
        @csrf
        <label for="files">Files (up to 20, 25 MB each)</label>
        <input id="files" type="file" name="files[]" multiple required>
        <label for="note">Note (optional)</label>
        <textarea id="note" name="note" placeholder="e.g. Meezan statement Jul–Dec"></textarea>
        <button type="submit">Upload</button>
    </form>
</main>
</body>
</html>
