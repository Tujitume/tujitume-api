<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Confirm Tujitume emails</title></head>
<body style="font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:1rem">
  <h1>Confirm Tujitume emails</h1>
  <p>Confirm that you want to receive Tujitume news and promotional emails. You can unsubscribe at any time.</p>
  <form method="post" action="{{ url('/api/v1/marketing/confirm/'.$token) }}">
    <button type="submit">Confirm subscription</button>
  </form>
</body>
</html>
