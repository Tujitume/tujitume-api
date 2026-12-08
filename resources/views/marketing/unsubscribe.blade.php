<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Unsubscribe from Tujitume</title></head>
<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:1rem">
  <h1>Unsubscribe from Tujitume emails</h1>
  <p>Stop receiving Tujitume news and promotional emails.</p>
  <form method="post" action="{{ url('/api/v1/marketing/unsubscribe/'.$token) }}">
    <button type="submit">Unsubscribe</button>
  </form>
</body>
</html>
