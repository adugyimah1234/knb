<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="RetailPro is the connected operating system for modern retail teams — POS, inventory, accounting, workforce, and reporting in one clear workspace.">
    <title>RetailPro — The operating system for retail</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap');

        :root {
            --background: #ffffff;
            --foreground: #121416;
            --muted: #6d747c;
            --muted-2: #9ba1a8;
            --line: #e8eaed;
            --soft: #f6f7f8;
            --soft-2: #f0f2f4;
            --accent: #155eef;
            --accent-soft: #eaf1ff;
            --green: #20a474;
            --orange: #f79009;
            --radius: 18px;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body {
            margin: 0;
            color: var(--foreground);
            background: var(--background);
            font-family: "DM Sans", Arial, sans-serif;
            line-height: 1.55;
            -webkit-font-smoothing: antialiased;
        }
        body.menu-open { overflow: hidden; }
        a { color: inherit; text-decoration: none; }
        button { font: inherit; cursor: pointer; }
        .container { width: min(1180px, calc(100% - 40px)); margin-inline: auto; }
        .section { padding: 112px 0; }
        .section-soft { background: var(--soft); }
        .section-head { max-width: 780px; margin: 0 auto 58px; text-align: center; }
        .section-head.left { margin: 0 0 54px; text-align: left; }
        .section-head h2 {
            margin: 18px 0 18px;
            font-family: "Manrope", "DM Sans", sans-serif;
            font-size: clamp(42px, 5vw, 64px);
            line-height: 1.03;
            letter-spacing: -.055em;
        }
        .section-head p { max-width: 660px; margin: 0 auto; color: var(--muted); font-size: 18px; }
        .section-head.left p { margin: 0; }
        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--accent);
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .11em;
            text-transform: uppercase;
        }
        .eyebrow::before {
            content: "";
            width: 7px;
            height: 7px;
            border-radius: 2px;
            background: var(--accent);
            transform: rotate(45deg);
        }

        header {
            position: sticky;
            top: 0;
            z-index: 50;
            background: rgba(255,255,255,.88);
            border-bottom: 1px solid transparent;
            backdrop-filter: blur(18px);
            transition: border-color .2s;
        }
        header.scrolled { border-color: var(--line); }
        .nav { height: 76px; display: flex; align-items: center; justify-content: space-between; gap: 28px; }
        .brand { display: flex; align-items: center; gap: 10px; font-family: "Manrope", sans-serif; font-size: 18px; font-weight: 800; letter-spacing: -.04em; }
        .brand-mark {
            width: 34px;
            height: 34px;
            display: grid;
            place-items: center;
            border-radius: 10px;
            background: var(--foreground);
            color: white;
            font-size: 14px;
        }
        .nav-links { display: flex; align-items: center; gap: 28px; font-size: 14px; font-weight: 600; }
        .nav-links a { color: #4f5660; transition: color .2s; }
        .nav-links a:hover { color: var(--foreground); }
        .nav-actions { display: flex; align-items: center; gap: 9px; }
        .menu-button { display: none; border: 0; background: transparent; padding: 10px; }
        .button {
            min-height: 46px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 0 18px;
            border: 1px solid var(--line);
            border-radius: 10px;
            background: white;
            color: var(--foreground);
            font-size: 14px;
            font-weight: 700;
            transition: transform .2s, box-shadow .2s, background .2s, border-color .2s;
        }
        .button:hover { transform: translateY(-2px); box-shadow: 0 10px 24px rgba(18,20,22,.09); }
        .button-primary { border-color: var(--accent); background: var(--accent); color: white; }
        .button-primary:hover { background: #0d4fd6; }
        .button-dark { border-color: var(--foreground); background: var(--foreground); color: white; }
        .button svg { width: 17px; height: 17px; }

        .hero {
            position: relative;
            padding: 92px 0 0;
            overflow: hidden;
            background:
                radial-gradient(circle at 50% 8%, rgba(21,94,239,.09), transparent 28%),
                linear-gradient(to bottom, #fff 0%, #fff 70%, var(--soft) 100%);
        }
        .hero-copy { max-width: 940px; margin: 0 auto; text-align: center; }
        .hero h1 {
            margin: 22px 0 22px;
            font-family: "Manrope", "DM Sans", sans-serif;
            font-size: clamp(62px, 7.3vw, 96px);
            line-height: .98;
            letter-spacing: -.075em;
        }
        .hero h1 span { color: var(--accent); }
        .hero-lead { max-width: 720px; margin: 0 auto; color: var(--muted); font-size: clamp(18px, 1.8vw, 21px); }
        .hero-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 30px; }
        .hero-note { display: flex; justify-content: center; align-items: center; gap: 8px; margin-top: 17px; color: var(--muted-2); font-size: 12px; }
        .hero-note i { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }

        .hero-preview {
            position: relative;
            width: min(1080px, calc(100% - 40px));
            margin: 72px auto -64px;
            padding: 10px;
            border: 1px solid var(--line);
            border-radius: 22px;
            background: rgba(255,255,255,.78);
            box-shadow: 0 28px 80px rgba(18,20,22,.13);
        }
        .hero-preview::before {
            content: "";
            position: absolute;
            inset: -1px;
            z-index: -1;
            border-radius: inherit;
            background: linear-gradient(110deg, rgba(21,94,239,.22), transparent 28%, transparent 72%, rgba(32,164,116,.18));
            filter: blur(18px);
        }
        .preview-window {
            min-height: 545px;
            display: grid;
            grid-template-columns: 210px 1fr;
            overflow: hidden;
            border: 1px solid var(--line);
            border-radius: 14px;
            background: #f8f9fa;
        }
        .preview-sidebar { padding: 22px 16px; border-right: 1px solid var(--line); background: white; }
        .preview-logo { display: flex; align-items: center; gap: 8px; margin-bottom: 28px; font-size: 12px; font-weight: 800; }
        .preview-logo i { width: 24px; height: 24px; display: grid; place-items: center; border-radius: 7px; background: var(--foreground); color: white; font-style: normal; }
        .preview-nav { display: grid; gap: 8px; }
        .preview-nav span { padding: 9px 10px; border-radius: 8px; color: #737982; font-size: 10px; }
        .preview-nav span.active { background: var(--accent-soft); color: var(--accent); font-weight: 700; }
        .preview-main { padding: 22px 26px 26px; }
        .preview-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 22px; }
        .preview-top strong { font-size: 14px; }
        .preview-top span { padding: 7px 10px; border: 1px solid var(--line); border-radius: 999px; color: var(--muted); font-size: 9px; }
        .preview-metrics { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .preview-metric { padding: 17px; border: 1px solid var(--line); border-radius: 12px; background: white; }
        .preview-metric span { display: block; color: var(--muted); font-size: 9px; }
        .preview-metric strong { display: block; margin-top: 6px; font-size: 20px; letter-spacing: -.04em; }
        .preview-metric small { color: var(--green); font-size: 8px; }
        .preview-chart { height: 220px; margin-top: 12px; padding: 18px; border: 1px solid var(--line); border-radius: 12px; background: white; }
        .preview-chart span { display: block; margin-bottom: 12px; font-size: 10px; font-weight: 700; }
        .preview-chart-area {
            position: relative;
            height: 155px;
            background:
                linear-gradient(#edf0f3 1px, transparent 1px) 0 0 / 100% 38px,
                linear-gradient(112deg, transparent 0 39%, var(--accent) 40%, var(--accent) 41%, transparent 42%) 0 0 / 100% 100%;
            clip-path: polygon(0 72%, 11% 62%, 24% 68%, 36% 40%, 48% 50%, 61% 25%, 74% 37%, 87% 15%, 100% 20%, 100% 100%, 0 100%);
            background-color: rgba(21,94,239,.09);
        }
        .preview-bottom { display: grid; grid-template-columns: 1.25fr .75fr; gap: 12px; margin-top: 12px; }
        .preview-panel { min-height: 120px; padding: 15px; border: 1px solid var(--line); border-radius: 12px; background: white; }
        .preview-panel strong { display: block; font-size: 10px; }
        .preview-row { display: flex; justify-content: space-between; gap: 10px; margin-top: 12px; font-size: 8px; }
        .preview-row i { width: 45%; height: 5px; border-radius: 999px; background: #e5e8ec; }
        .preview-ring { width: 68px; height: 68px; margin: 14px auto 0; border-radius: 50%; background: conic-gradient(var(--accent) 0 78%, #edf0f3 78%); position: relative; }
        .preview-ring::after { content: "78%"; position: absolute; inset: 11px; display: grid; place-items: center; border-radius: 50%; background: white; font-size: 10px; font-weight: 800; }

        .trust { padding: 105px 0 52px; }
        .trust-row { display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 54px; color: #a1a6ad; }
        .trust-row span { font-family: "Manrope", sans-serif; font-size: 15px; font-weight: 800; letter-spacing: -.02em; }

        .blocks-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
        .block-card {
            min-height: 290px;
            padding: 28px;
            border: 1px solid var(--line);
            border-radius: var(--radius);
            background: white;
            transition: transform .25s, box-shadow .25s, border-color .25s;
        }
        .block-card:hover { transform: translateY(-5px); border-color: #d4d9df; box-shadow: 0 20px 50px rgba(18,20,22,.08); }
        .block-icon {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            background: var(--accent-soft);
            color: var(--accent);
        }
        .block-card:nth-child(2) .block-icon { background: #e8f8f2; color: var(--green); }
        .block-card:nth-child(3) .block-icon { background: #fff4e5; color: var(--orange); }
        .block-card:nth-child(4) .block-icon { background: #f1efff; color: #7259db; }
        .block-card:nth-child(5) .block-icon { background: #ffeef0; color: #d92d4b; }
        .block-card:nth-child(6) .block-icon { background: #e9f7fc; color: #2686a8; }
        .block-card h3 { margin: 22px 0 9px; font-family: "Manrope", sans-serif; font-size: 21px; letter-spacing: -.035em; }
        .block-card p { margin: 0; color: var(--muted); font-size: 14px; }
        .block-card a { display: inline-flex; align-items: center; gap: 7px; margin-top: 22px; color: var(--accent); font-size: 13px; font-weight: 700; }

        .connected-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .connected-card {
            position: relative;
            min-height: 410px;
            padding: 34px;
            border: 1px solid var(--line);
            border-radius: 22px;
            background: white;
            overflow: hidden;
        }
        .connected-card.dark { background: #14171b; color: white; }
        .connected-card h3 { max-width: 440px; margin: 17px 0 12px; font-family: "Manrope", sans-serif; font-size: 31px; line-height: 1.1; letter-spacing: -.045em; }
        .connected-card p { max-width: 480px; margin: 0; color: var(--muted); }
        .connected-card.dark p { color: #aab0b7; }
        .flow-ui { position: absolute; left: 34px; right: 34px; bottom: 32px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
        .flow-step { padding: 14px 11px; border: 1px solid var(--line); border-radius: 12px; background: var(--soft); }
        .flow-step strong { display: block; color: var(--accent); font-size: 10px; }
        .flow-step span { display: block; margin-top: 6px; color: var(--muted); font-size: 10px; }
        .connected-card.dark .flow-step { border-color: rgba(255,255,255,.12); background: rgba(255,255,255,.05); }
        .connected-card.dark .flow-step strong { color: #82aaff; }
        .connected-card.dark .flow-step span { color: #aab0b7; }
        .mini-ui { position: absolute; left: 34px; right: 34px; bottom: 32px; display: grid; gap: 9px; }
        .mini-row { display: grid; grid-template-columns: 30px 1fr auto; align-items: center; gap: 11px; padding: 12px; border: 1px solid var(--line); border-radius: 12px; background: var(--soft); font-size: 11px; font-weight: 700; }
        .mini-row i { width: 30px; height: 30px; border-radius: 9px; background: var(--accent-soft); }
        .mini-row small { color: var(--muted); font-size: 9px; }

        .steps-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
        .step-card { padding: 30px; border-top: 1px solid var(--line); }
        .step-card strong { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 50%; background: var(--foreground); color: white; font-size: 12px; }
        .step-card h3 { margin: 21px 0 8px; font-family: "Manrope", sans-serif; font-size: 20px; letter-spacing: -.03em; }
        .step-card p { margin: 0; color: var(--muted); font-size: 14px; }

        .quote {
            padding: 96px 0;
            background: var(--foreground);
            color: white;
        }
        .quote-grid { display: grid; grid-template-columns: .45fr 1fr; gap: 70px; align-items: start; }
        .quote-mark { color: var(--accent); font-family: Georgia, serif; font-size: 140px; line-height: .6; }
        .quote blockquote { margin: 0; font-family: "Manrope", sans-serif; font-size: clamp(30px, 4vw, 48px); line-height: 1.12; letter-spacing: -.045em; }
        .quote cite { display: block; margin-top: 27px; color: #9fa6ae; font-size: 14px; font-style: normal; }

        .cta {
            padding: 104px 0;
            background: var(--accent);
            color: white;
        }
        .cta-grid { display: grid; grid-template-columns: 1fr auto; gap: 50px; align-items: end; }
        .cta h2 { max-width: 820px; margin: 18px 0 0; font-family: "Manrope", sans-serif; font-size: clamp(48px, 6vw, 78px); line-height: 1.02; letter-spacing: -.06em; }
        .cta .eyebrow { color: #dce6ff; }
        .cta-actions { display: grid; gap: 10px; }
        .cta .button { border-color: white; background: white; color: var(--foreground); }

        footer { padding: 68px 0 28px; background: #0d0f11; color: white; }
        .footer-grid { display: grid; grid-template-columns: 1.6fr repeat(3, .55fr); gap: 55px; }
        .footer-brand p { max-width: 340px; color: #8e949b; }
        footer h4 { margin: 0 0 17px; color: #d8dbde; font-size: 12px; text-transform: uppercase; letter-spacing: .11em; }
        footer ul { list-style: none; margin: 0; padding: 0; }
        footer li + li { margin-top: 12px; }
        footer li a { color: #8e949b; font-size: 13px; }
        footer li a:hover { color: white; }
        .footer-bottom { display: flex; justify-content: space-between; gap: 20px; margin-top: 58px; padding-top: 24px; border-top: 1px solid rgba(255,255,255,.1); color: #727980; font-size: 12px; }

        @media (max-width: 900px) {
            .nav-links {
                position: fixed;
                inset: 76px 0 auto;
                display: none;
                flex-direction: column;
                align-items: flex-start;
                padding: 30px 20px 40px;
                background: white;
                border-bottom: 1px solid var(--line);
            }
            .nav-links.open { display: flex; }
            .menu-button { display: block; }
            .hero { padding-top: 72px; }
            .preview-window { grid-template-columns: 70px 1fr; min-height: 470px; }
            .preview-sidebar { padding: 17px 10px; }
            .preview-logo span { display: none; }
            .preview-nav span { overflow: hidden; height: 34px; padding: 9px; color: transparent; }
            .preview-main { padding: 16px; }
            .preview-metrics { grid-template-columns: 1fr 1fr; }
            .preview-metric:last-child { display: none; }
            .preview-chart { height: 185px; }
            .preview-chart-area { height: 120px; }
            .preview-bottom { grid-template-columns: 1fr; }
            .preview-panel:last-child { display: none; }
            .blocks-grid { grid-template-columns: 1fr 1fr; }
            .connected-grid { grid-template-columns: 1fr; }
            .steps-grid { grid-template-columns: 1fr; }
            .quote-grid { grid-template-columns: 1fr; gap: 35px; }
            .quote-mark { font-size: 100px; }
            .cta-grid { grid-template-columns: 1fr; gap: 34px; }
            .cta-actions { display: flex; flex-wrap: wrap; }
            .footer-grid { grid-template-columns: 1.5fr 1fr 1fr; }
            .footer-brand { grid-column: 1 / -1; }
        }
        @media (max-width: 620px) {
            .container { width: min(100% - 28px, 1180px); }
            .section { padding: 82px 0; }
            .nav { height: 72px; }
            .nav-links { inset: 72px 0 auto; }
            .nav-actions .button { display: none; }
            .hero { padding-top: 60px; }
            .hero h1 { font-size: clamp(52px, 16vw, 72px); }
            .hero-preview { width: calc(100% - 28px); margin-top: 54px; padding: 7px; }
            .preview-window { grid-template-columns: 44px 1fr; min-height: 400px; }
            .preview-main { padding: 11px; }
            .preview-metrics { grid-template-columns: 1fr 1fr; gap: 7px; }
            .preview-metric { padding: 11px; }
            .preview-metric strong { font-size: 15px; }
            .preview-chart { height: 145px; padding: 12px; }
            .preview-chart-area { height: 88px; }
            .preview-bottom { display: none; }
            .trust { padding-top: 95px; }
            .trust-row { gap: 28px; }
            .blocks-grid { grid-template-columns: 1fr; }
            .block-card { min-height: 0; }
            .connected-card { min-height: 450px; padding: 26px; }
            .flow-ui { left: 26px; right: 26px; grid-template-columns: 1fr 1fr; }
            .mini-ui { left: 26px; right: 26px; }
            .footer-grid { grid-template-columns: 1fr 1fr; gap: 36px; }
            .footer-brand { grid-column: 1 / -1; }
            .footer-bottom { flex-direction: column; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; scroll-behavior: auto !important; }
        }
    </style>
</head>
<body>
    <header id="header">
        <div class="container nav">
            <a class="brand" href="#" aria-label="RetailPro home"><span class="brand-mark">R</span><span>RetailPro</span></a>
            <nav class="nav-links" id="nav-links" aria-label="Main navigation">
                <a href="#platform">Platform</a>
                <a href="#capabilities">Capabilities</a>
                <a href="#workflow">How it works</a>
                <a href="#control">Control</a>
            </nav>
            <div class="nav-actions">
                <a class="button" href="http://localhost:3000/pages/auth/login">Sign in</a>
                <a class="button button-primary" href="#platform">Explore RetailPro</a>
                <button class="menu-button" id="menu-button" type="button" aria-label="Open menu" aria-expanded="false">
                    <svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                </button>
            </div>
        </div>
    </header>

    <main>
        <section class="hero">
            <div class="container hero-copy">
                <span class="eyebrow">The retail operating system</span>
                <h1>Everything your retail business needs. <span>One clear workspace.</span></h1>
                <p class="hero-lead">RetailPro brings POS, inventory, sales, accounting, workforce, and reporting together — so your team spends less time stitching work together and more time moving the business forward.</p>
                <div class="hero-actions">
                    <a class="button button-primary" href="#platform">Explore the platform <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    <a class="button" href="#capabilities">See capabilities</a>
                </div>
                <p class="hero-note"><i></i> Built for growing stores, teams, and multi-location operations</p>
            </div>

            <div class="hero-preview" aria-label="RetailPro dashboard preview">
                <div class="preview-window">
                    <aside class="preview-sidebar">
                        <div class="preview-logo"><i>R</i><span>RetailPro</span></div>
                        <div class="preview-nav"><span class="active">Overview</span><span>Point of sale</span><span>Inventory</span><span>Sales</span><span>Accounting</span><span>Workforce</span></div>
                    </aside>
                    <div class="preview-main">
                        <div class="preview-top"><strong>Business overview</strong><span>Today · 09:42</span></div>
                        <div class="preview-metrics">
                            <div class="preview-metric"><span>Net sales</span><strong>GH₵ 18.4k</strong><small>+12.8% today</small></div>
                            <div class="preview-metric"><span>Orders</span><strong>248</strong><small>+8.2% today</small></div>
                            <div class="preview-metric"><span>Stock value</span><strong>GH₵ 92k</strong><small>Healthy</small></div>
                        </div>
                        <div class="preview-chart"><span>Sales performance</span><div class="preview-chart-area"></div></div>
                        <div class="preview-bottom">
                            <div class="preview-panel"><strong>Top products</strong><div class="preview-row"><span>Daily essentials</span><i></i></div><div class="preview-row"><span>Home & living</span><i></i></div><div class="preview-row"><span>Personal care</span><i></i></div></div>
                            <div class="preview-panel"><strong>Stock health</strong><div class="preview-ring"></div></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="trust">
            <div class="container">
                <div class="trust-row" aria-label="RetailPro platform qualities">
                    <span>One workspace</span>
                    <span>Role-aware access</span>
                    <span>Live visibility</span>
                    <span>Multi-location</span>
                    <span>Built for Ghana</span>
                </div>
            </div>
        </section>

        <section class="section" id="platform">
            <div class="container">
                <div class="section-head">
                    <span class="eyebrow">One connected platform</span>
                    <h2>Built from the work your business does every day.</h2>
                    <p>RetailPro is a complete operating workspace — designed around the real flow of a retail team, not a collection of disconnected tools.</p>
                </div>
                <div class="blocks-grid" id="capabilities">
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 7h16l-2 10H6L4 7Z"/><path d="M8 7a4 4 0 0 1 8 0"/></svg></div>
                        <h3>Fast point of sale</h3>
                        <p>Checkout, split payments, cashier shifts, taxes, returns, and refunds — all in one focused flow.</p>
                        <a href="#workflow">Explore POS <span>→</span></a>
                    </article>
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 5h16v14H4z"/><path d="M4 10h16M9 10v9"/></svg></div>
                        <h3>Connected inventory</h3>
                        <p>Track products, variants, stock balances, transfers, counts, purchases, and movement history.</p>
                        <a href="#workflow">Explore inventory <span>→</span></a>
                    </article>
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19V5M4 19h16"/><path d="M8 15l3-4 3 2 4-6"/></svg></div>
                        <h3>Accounting in context</h3>
                        <p>Turn daily activity into journals, fiscal periods, reports, payables, assets, and reconciliations.</p>
                        <a href="#workflow">Explore accounting <span>→</span></a>
                    </article>
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0 1 12 0M16 4a3 3 0 0 1 0 6M17 14a5 5 0 0 1 4 4"/></svg></div>
                        <h3>People and payroll</h3>
                        <p>Manage employees, departments, attendance, shifts, leave, and configurable payroll together.</p>
                        <a href="#workflow">Explore workforce <span>→</span></a>
                    </article>
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="8" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="10" cy="18" r="2"/></svg></div>
                        <h3>Clear role controls</h3>
                        <p>Give every team the access they need — and keep sensitive actions with the right people.</p>
                        <a href="#control">Explore controls <span>→</span></a>
                    </article>
                    <article class="block-card">
                        <div class="block-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19V5M4 19h16"/><path d="M8 15l3-4 3 2 4-6"/></svg></div>
                        <h3>Reporting that answers</h3>
                        <p>Understand sales, stock, cashier performance, tax, and business health at a glance.</p>
                        <a href="#workflow">Explore reports <span>→</span></a>
                    </article>
                </div>
            </div>
        </section>

        <section class="section section-soft" id="workflow">
            <div class="container">
                <div class="section-head left">
                    <span class="eyebrow">Designed around your flow</span>
                    <h2>From the counter to the close — one connected flow.</h2>
                    <p>RetailPro keeps the work moving without forcing your team to become the integration layer.</p>
                </div>
                <div class="connected-grid">
                    <article class="connected-card dark">
                        <span class="eyebrow">A shared source of truth</span>
                        <h3>Every transaction carries its context.</h3>
                        <p>Checkout, stock, tax, payments, and returns stay connected from the first scan to the final report.</p>
                        <div class="flow-ui">
                            <div class="flow-step"><strong>01</strong><span>Checkout</span></div>
                            <div class="flow-step"><strong>02</strong><span>Stock</span></div>
                            <div class="flow-step"><strong>03</strong><span>Ledger</span></div>
                            <div class="flow-step"><strong>04</strong><span>Report</span></div>
                        </div>
                    </article>
                    <article class="connected-card">
                        <span class="eyebrow">Live operational view</span>
                        <h3>Know what needs attention now.</h3>
                        <p>Stock health, daily sales, low inventory, and team activity stay visible without a spreadsheet chase.</p>
                        <div class="mini-ui">
                            <div class="mini-row"><i></i><span>Low-stock alert</span><small>Review now</small></div>
                            <div class="mini-row"><i></i><span>Cashier shift</span><small>Reconciled</small></div>
                            <div class="mini-row"><i></i><span>Daily report</span><small>Ready</small></div>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section class="section" id="control">
            <div class="container">
                <div class="section-head">
                    <span class="eyebrow">Simple by design</span>
                    <h2>Three steps from busywork to clarity.</h2>
                    <p>RetailPro gives your team a calm, predictable rhythm for the work they already do.</p>
                </div>
                <div class="steps-grid">
                    <article class="step-card"><strong>01</strong><h3>Capture the work</h3><p>Sales, stock, people, and money enter the system in context — once.</p></article>
                    <article class="step-card"><strong>02</strong><h3>See the whole picture</h3><p>Live reports make the state of the business easy to understand.</p></article>
                    <article class="step-card"><strong>03</strong><h3>Act with confidence</h3><p>Clear controls keep the right work with the right person.</p></article>
                </div>
            </div>
        </section>

        <section class="quote">
            <div class="container quote-grid">
                <div class="quote-mark">“</div>
                <div>
                    <blockquote>RetailPro turns a complex retail operation into a single, understandable rhythm.</blockquote>
                    <cite>Built around the real work of store teams, managers, accountants, and owners.</cite>
                </div>
            </div>
        </section>

        <section class="cta">
            <div class="container cta-grid">
                <div>
                    <span class="eyebrow">Your next operating system</span>
                    <h2>Make every part of the business feel connected.</h2>
                </div>
                <div class="cta-actions">
                    <a class="button" href="#platform">Explore RetailPro</a>
                    <a class="button" href="http://localhost:3000/pages/auth/login">Open dashboard</a>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="footer-brand">
                    <a class="brand" href="#"><span class="brand-mark">R</span><span>RetailPro</span></a>
                    <p>The connected operating workspace for modern retail teams.</p>
                </div>
                <div><h4>Platform</h4><ul><li><a href="#platform">Overview</a></li><li><a href="#capabilities">Capabilities</a></li><li><a href="#workflow">Workflow</a></li></ul></div>
                <div><h4>Solutions</h4><ul><li><a href="#capabilities">POS</a></li><li><a href="#capabilities">Inventory</a></li><li><a href="#capabilities">Accounting</a></li></ul></div>
                <div><h4>Company</h4><ul><li><a href="#control">Control</a></li><li><a href="#platform">About</a></li><li><a href="http://localhost:3000/pages/auth/login">Sign in</a></li></ul></div>
            </div>
            <div class="footer-bottom"><span>© {{ date('Y') }} RetailPro. All rights reserved.</span><span>Built for connected retail operations.</span></div>
        </div>
    </footer>

    <script>
        const header = document.getElementById('header');
        const menuButton = document.getElementById('menu-button');
        const navLinks = document.getElementById('nav-links');

        window.addEventListener('scroll', () => header.classList.toggle('scrolled', window.scrollY > 12));

        menuButton.addEventListener('click', () => {
            const open = navLinks.classList.toggle('open');
            menuButton.setAttribute('aria-expanded', String(open));
            document.body.classList.toggle('menu-open', open);
        });

        navLinks.querySelectorAll('a').forEach(link => link.addEventListener('click', () => {
            navLinks.classList.remove('open');
            menuButton.setAttribute('aria-expanded', 'false');
            document.body.classList.remove('menu-open');
        }));
    </script>
</body>
</html>
