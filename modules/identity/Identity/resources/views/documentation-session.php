<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $logout ? 'Sign out' : 'Sign in' ?> · Edufy documentation</title>
    <style>
        :root { color-scheme: light dark; font: 100%/1.55 Inter, system-ui, sans-serif; }
        body { margin: 0; padding: 12vh 1.25rem; }
        main { margin: auto; max-width: 26rem; }
        h1 { font-size: clamp(1.75rem, 5vw, 2.35rem); line-height: 1.15; letter-spacing: -.035em; }
        input, button { font: inherit; }
        input { display: block; width: 100%; box-sizing: border-box; padding: .55rem .7rem; margin-top: .3rem; border: 1px solid GrayText; border-radius: .35rem; }
        button { cursor: pointer; padding: .55rem 1rem; border: 0; border-radius: .35rem; background: #3451b2; color: white; font-weight: 600; }
        a { margin-inline-start: .6rem; }
        :focus-visible { outline: .18rem solid #6382e6; outline-offset: .18rem; }
        [role=alert] { border-inline-start: .25rem solid #bd3434; padding-inline-start: .65rem; }
    </style>
</head>
<body>
<main>
    <h1><?= $logout ? 'Sign out of Edufy' : 'Sign in to Edufy documentation' ?></h1>
    <?php if ($logout) { ?>
        <form method="post" action="/documentation/logout">
            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
            <button type="submit">Sign out</button>
            <a href="/documentation/">Back to documentation</a>
        </form>
    <?php } else { ?>
        <?php if ($failed) { ?><p role="alert">Unable to sign in with these credentials.</p><?php } ?>
        <form method="post" action="/documentation/login">
            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <p><label>Email <input name="email" type="email" autocomplete="username" required></label></p>
            <p><label>Password <input name="password" type="password" autocomplete="current-password" required></label></p>
            <button type="submit">Sign in</button>
        </form>
    <?php } ?>
</main>
</body>
</html>
