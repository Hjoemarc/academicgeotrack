<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>Hiolin Academic Suite · Intelligent · Secured</title>
    <meta name="description" content="Full-stack academic ecosystem · RBAC · RFID · Geofencing · Face Recognition · Real-time Grading · by Joean Mark Hiolin">
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700;1,9..40,300&family=Syne:wght@600;700;800&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="https://unpkg.com/aos@2.3.1/dist/aos.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="https://cdn.plyr.io/3.7.8/plyr.css">
    
    <style>
        :root {
            /* Dynamic Tech Blue Theme */
            --primary: #1d4ed8;        /* Royal Blue */
            --primary-dark: #1e3a8a;   /* Deep Navy */
            --primary-mid: #2563eb;    /* Bright Blue */
            --primary-light: #eff6ff;  /* Ice Blue */
            
            --accent: #0ea5e9;         /* Cyan / Sky Blue */
            --accent-light: #e0f2fe;   /* Soft Cyan */
            --accent-dark: #0284c7;    /* Deep Cyan */
            
            --bg-main: #f8fafc;        /* Slate 50 */
            --bg-surface: #ffffff;     /* White */
            --bg-dark: #0f172a;        /* Slate 900 for dark sections */
            
            --text-main: #0f172a;      /* Slate 900 Text */
            --text-muted: #64748b;      /* Slate 500 Text */
            --border-color: #e2e8f0;   /* Slate 200 */
            
            --shadow-sm: 0 2px 8px rgba(29, 78, 216, 0.06);
            --shadow-md: 0 8px 24px rgba(29, 78, 216, 0.10);
            --shadow-lg: 0 20px 48px rgba(29, 78, 216, 0.16);
            
            --radius-lg: 1.25rem;
            --radius-xl: 1.75rem;
            --radius-2xl: 2.5rem;
            --transition: all 0.35s cubic-bezier(0.22, 0.9, 0.3, 1);
        }

        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        html { scroll-behavior: smooth; scroll-padding-top: 80px; }
        body {
            background: var(--bg-main);
            color: var(--text-main);
            font-family: 'DM Sans', sans-serif;
            overflow-x: hidden;
            line-height: 1.6;
        }
        h1, h2, h3, h4, h5, h6, .brand { font-family: 'Syne', sans-serif; letter-spacing: -0.03em; }

        .skip-link {
            position: absolute; top: -44px; left: 12px;
            background: var(--primary); color: #fff;
            padding: 8px 18px; border-radius: 0 0 8px 8px;
            text-decoration: none; z-index: 9999; font-weight: 600;
            transition: top 0.2s;
        }
        .skip-link:focus { top: 0; }

        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: var(--bg-main); }
        ::-webkit-scrollbar-thumb { background: var(--primary); border-radius: 6px; }

        #meshCanvas {
            position: fixed; top: 0; left: 0;
            width: 100vw; height: 100vh;
            z-index: -2; opacity: 0.5; pointer-events: none;
        }
        .gradient-overlay {
            position: fixed; inset: 0; z-index: -1; pointer-events: none;
            background: radial-gradient(ellipse 80% 60% at 20% 40%, rgba(239,246,255,0.7) 0%, transparent 70%);
        }

        /* ── NAVBAR ── */
        .navbar {
            padding: 1rem 0;
            background: rgba(248,250,252,0.88);
            backdrop-filter: blur(20px) saturate(200%);
            -webkit-backdrop-filter: blur(20px) saturate(200%);
            border-bottom: 1px solid transparent;
            transition: var(--transition);
            z-index: 1050;
        }
        .navbar-scrolled {
            padding: 0.55rem 0;
            border-bottom-color: var(--border-color);
            box-shadow: var(--shadow-sm);
        }
        .navbar-brand .brand {
            font-size: 1.9rem;
            background: linear-gradient(135deg, var(--primary) 40%, var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        .nav-link {
            color: var(--text-muted) !important;
            font-weight: 500; font-size: 0.95rem;
            padding: 0.45rem 1rem !important;
            border-radius: 50px;
            transition: var(--transition);
        }
        .nav-link:hover, .nav-link.active {
            color: var(--primary) !important;
            background: var(--primary-light);
        }
        .btn-portal {
            background: linear-gradient(135deg, var(--primary-mid), var(--primary-dark));
            color: #fff !important; border: none;
            border-radius: 50px; padding: 0.6rem 1.6rem !important;
            font-weight: 600; font-size: 0.9rem;
            box-shadow: 0 6px 18px rgba(29, 78, 216, 0.28);
            transition: var(--transition); position: relative; overflow: hidden;
        }
        .btn-portal:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 28px rgba(29, 78, 216, 0.38);
        }
        .btn-outline-gold {
            border: 2px solid var(--accent); color: var(--text-main);
            border-radius: 50px; padding: 0.6rem 1.6rem;
            font-weight: 600; font-size: 0.9rem;
            background: transparent; transition: var(--transition);
        }
        .btn-outline-gold:hover {
            background: var(--accent); color: #fff;
            box-shadow: 0 6px 18px rgba(14, 165, 233, 0.35);
            transform: translateY(-2px);
            border-color: var(--accent);
        }

        /* ── HERO ── */
        .hero {
            min-height: 100vh;
            display: flex; align-items: center;
            padding: clamp(100px,14vw,140px) 0 clamp(60px,8vw,100px);
        }
        .hero-badge {
            display: inline-flex; align-items: center; gap: 0.5rem;
            background: var(--primary-light); color: var(--primary);
            padding: 0.45rem 1.2rem; border-radius: 50px;
            font-weight: 700; font-size: 0.83rem; letter-spacing: 0.01em;
            margin-bottom: 1.8rem; border: 1px solid rgba(29, 78, 216, 0.18);
        }
        .hero h1 {
            font-size: clamp(2.6rem, 6.5vw, 5.2rem);
            line-height: 1.02; margin-bottom: 1.4rem;
        }
        .typewriter {
            background: linear-gradient(135deg, var(--primary), var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent;
            background-clip: text;
            border-right: 3px solid var(--accent);
            padding-right: 6px;
            animation: blink 0.9s step-end infinite;
            transition: opacity 0.15s;
        }
        @keyframes blink { from,to{border-color:transparent} 50%{border-color:var(--accent)} }
        .hero-lead {
            font-size: clamp(1rem, 2.2vw, 1.18rem);
            color: var(--text-muted); max-width: 540px;
            margin-bottom: 2.4rem; line-height: 1.7;
        }
        .hero-stats {
            display: flex; gap: 2rem; flex-wrap: wrap;
            margin-top: 2.8rem; padding-top: 2rem;
            border-top: 1px solid var(--border-color);
        }
        .stat-item .stat-num {
            font-family: 'Syne', sans-serif; font-size: 1.8rem;
            font-weight: 800; color: var(--primary); line-height: 1;
        }
        .stat-item .stat-label { font-size: 0.8rem; color: var(--text-muted); font-weight: 500; }
        .hero-img-wrap { position: relative; }
        .hero-img-wrap::before {
            content: ''; position: absolute; inset: -1.5rem;
            background: conic-gradient(from 0deg, var(--primary-light), var(--accent-light), var(--primary-light));
            border-radius: var(--radius-2xl); z-index: 0;
            animation: rotateConic 12s linear infinite; opacity: 0.7;
        }
        @keyframes rotateConic { to { transform: rotate(360deg); } }
        .hero-img {
            position: relative; z-index: 1;
            width: 100%; border-radius: var(--radius-2xl);
            box-shadow: var(--shadow-lg); border: 6px solid #fff;
            object-fit: cover; transition: transform 0.6s ease;
        }
        .hero-img:hover { transform: scale(1.02); }

        /* ── SECTION COMMON ── */
        .section-tag {
            display: inline-block;
            background: var(--primary-light); color: var(--primary);
            padding: 0.4rem 1.1rem; border-radius: 50px;
            font-weight: 700; font-size: 0.8rem; letter-spacing: 0.04em;
            text-transform: uppercase; margin-bottom: 1rem;
        }
        .section-tag.gold { background: var(--accent-light); color: var(--accent-dark); }

        /* ── BENTO GRID ── */
        .bento-grid {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: clamp(0.8rem, 2vw, 1.5rem);
        }
        .bento-card {
            background: var(--bg-surface);
            border-radius: var(--radius-xl);
            padding: clamp(1.2rem, 3vw, 2rem);
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm);
            transition: var(--transition);
            position: relative; overflow: hidden;
            transform-style: preserve-3d; will-change: transform;
        }
        .bento-card::before {
            content: ''; position: absolute; inset: 0;
            background: radial-gradient(600px circle at var(--x,50%) var(--y,50%), rgba(29, 78, 216, 0.05), transparent 45%);
            opacity: 0; transition: opacity 0.3s; pointer-events: none;
        }
        .bento-card:hover::before { opacity: 1; }
        .bento-card:hover {
            transform: translateY(-6px) scale(1.005);
            box-shadow: var(--shadow-lg); border-color: rgba(29, 78, 216, 0.2);
        }
        .bento-large  { grid-column: span 12; }
        .bento-medium { grid-column: span 6; }
        .bento-small  { grid-column: span 4; }

        @media (max-width: 992px) {
            .bento-medium { grid-column: span 12; }
            .bento-small  { grid-column: span 6; }
        }
        @media (max-width: 576px) {
            .bento-small  { grid-column: span 12; }
        }

        .card-icon {
            width: 50px; height: 50px;
            background: var(--primary-light); color: var(--primary);
            border-radius: 14px; display: flex; align-items: center;
            justify-content: center; font-size: 1.4rem;
            margin-bottom: 1.1rem; transition: var(--transition); flex-shrink: 0;
        }
        .bento-card:hover .card-icon { background: var(--primary); color: #fff; transform: rotate(5deg); }
        .card-title {
            font-family: 'Syne', sans-serif; font-size: clamp(1rem, 2vw, 1.15rem);
            font-weight: 700; margin-bottom: 0.5rem;
        }
        .check-list { list-style: none; margin-top: 0.8rem; }
        .check-list li {
            display: flex; align-items: flex-start; gap: 0.5rem;
            font-size: 0.88rem; color: var(--text-muted); padding: 0.25rem 0;
        }
        .check-list li i { color: var(--primary); font-size: 0.85rem; flex-shrink: 0; margin-top: 2px; }

        .mf-box {
            background: var(--bg-main); border-radius: 1rem;
            padding: 1.2rem 1.4rem; height: 100%;
            border: 1px solid var(--border-color); transition: var(--transition);
        }
        .mf-box:hover {
            background: #fff; border-color: var(--accent);
            transform: translateY(-3px); box-shadow: var(--shadow-md);
        }
        .mf-box h6 { font-family: 'Syne', sans-serif; font-size: 0.92rem; font-weight: 700; }

        .grade-calc {
            background: var(--bg-main); border-radius: 1rem;
            padding: 1.4rem; margin-top: 1rem; border: 1px solid var(--border-color);
        }
        .grade-calc input[type=range] { width: 100%; accent-color: var(--primary); }
        .grade-calc .form-label { font-weight: 600; font-size: 0.85rem; color: var(--text-muted); }
        .grade-result {
            background: var(--primary-light); border-radius: 0.75rem;
            padding: 0.75rem 1rem; margin-top: 0.75rem;
            display: flex; justify-content: space-between; align-items: center;
        }
        .grade-result .label { font-size: 0.82rem; color: var(--text-muted); font-weight: 500; }
        .grade-result .value { font-family: 'Syne', sans-serif; font-weight: 800; font-size: 1.3rem; color: var(--primary); }

        .badge-strip { display: flex; flex-wrap: wrap; gap: 0.6rem; margin-top: 1rem; }
        .badge-pill {
            display: inline-flex; align-items: center; gap: 0.4rem;
            background: var(--bg-main); border: 1px solid var(--border-color);
            padding: 0.35rem 0.9rem; border-radius: 50px;
            font-size: 0.8rem; font-weight: 600; color: var(--text-main); transition: var(--transition);
        }
        .badge-pill:hover { background: var(--accent-light); border-color: var(--accent); color: var(--accent-dark); }

        .role-card {
            background: var(--bg-main); border-radius: var(--radius-lg);
            padding: 1.4rem; border: 1px solid var(--border-color); height: 100%;
            transition: var(--transition);
        }
        .role-card:hover { background: #fff; box-shadow: var(--shadow-md); transform: translateY(-3px); }
        .role-badge {
            display: inline-flex; align-items: center; gap: 0.4rem;
            padding: 0.3rem 0.85rem; border-radius: 50px;
            font-size: 0.75rem; font-weight: 700; letter-spacing: 0.04em;
            margin-bottom: 0.9rem; text-transform: uppercase;
        }
        .role-badge.admin  { background: #e0e7ff; color: #3730a3; }
        .role-badge.teacher{ background: var(--primary-light); color: var(--primary); }
        .role-badge.student{ background: var(--accent-light); color: var(--accent-dark); }
        .role-card h6 { font-family: 'Syne', sans-serif; font-size: 0.95rem; font-weight: 700; margin-bottom: 0.6rem; }

        .pulse-card {
            background: var(--bg-surface); border-radius: var(--radius-xl);
            padding: clamp(1.2rem,3vw,2rem); border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm); height: 100%;
        }
        .chart-container { position: relative; height: 300px; width: 100%; }
        .feed-container {
            max-height: 300px; overflow-y: auto; padding-right: 4px;
            scrollbar-width: thin; scrollbar-color: var(--primary) transparent;
        }
        .feed-container::-webkit-scrollbar { width: 4px; }
        .feed-container::-webkit-scrollbar-thumb { background: var(--primary); border-radius: 4px; }
        .feed-item {
            padding: 0.85rem 0.9rem; border-bottom: 1px solid var(--border-color);
            display: flex; gap: 0.9rem; align-items: flex-start;
            animation: fadeSlide 0.4s ease forwards;
            border-radius: 0.75rem; cursor: pointer; transition: var(--transition);
        }
        .feed-item:hover { background: var(--primary-light); transform: translateX(4px); }
        @keyframes fadeSlide { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }
        .feed-icon {
            width: 38px; height: 38px; border-radius: 10px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.1rem; flex-shrink: 0; color: #fff;
        }
        .feed-text { font-size: 0.87rem; color: var(--text-main); font-weight: 500; margin-bottom: 0.15rem; }
        .feed-time { font-size: 0.73rem; color: var(--text-muted); }

        .reel-wrap {
            border-radius: var(--radius-2xl); overflow: hidden;
            box-shadow: var(--shadow-lg); border: 6px solid #fff; background: #000;
            transition: box-shadow 0.4s;
        }
        .reel-wrap:hover { box-shadow: 0 32px 60px -20px rgba(29, 78, 216, 0.35); }

        .contact-link {
            display: flex; align-items: center; gap: 0.9rem;
            text-decoration: none; color: var(--text-main);
            padding: 0.8rem 1rem; border-radius: 0.85rem;
            border: 1px solid var(--border-color); transition: var(--transition); margin-bottom: 0.9rem;
        }
        .contact-link:hover {
            background: var(--primary-light); border-color: rgba(29, 78, 216, 0.2);
            color: var(--primary); transform: translateX(4px);
        }
        .contact-link-icon {
            width: 44px; height: 44px; border-radius: 12px;
            background: var(--bg-main); display: flex; align-items: center;
            justify-content: center; font-size: 1.2rem; flex-shrink: 0;
            color: var(--primary); transition: var(--transition);
        }
        .contact-link:hover .contact-link-icon { background: var(--primary); color: #fff; }
        .form-control, .form-control:focus {
            background: var(--bg-main); border: 1px solid var(--border-color);
            border-radius: 0.9rem; padding: 0.9rem 1.1rem;
            color: var(--text-main); box-shadow: none; font-family: 'DM Sans', sans-serif;
        }
        .form-control:focus { border-color: var(--primary); background: #fff; box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.15); }
        .form-label { font-weight: 600; font-size: 0.82rem; color: var(--text-muted); letter-spacing: 0.02em; }

        footer { background: var(--bg-dark); color: rgba(255,255,255,0.6); padding: 3.5rem 0 2rem; }
        .footer-brand {
            font-family: 'Syne', sans-serif; font-size: 1.5rem; font-weight: 800;
            background: linear-gradient(135deg, #fff, var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent;
            background-clip: text; margin-bottom: 0.4rem;
        }
        .footer-link { color: rgba(255,255,255,0.5); text-decoration: none; font-size: 0.88rem; transition: color 0.2s; }
        .footer-link:hover { color: var(--accent); }
        .footer-social a {
            width: 38px; height: 38px; border-radius: 10px;
            display: inline-flex; align-items: center; justify-content: center;
            background: rgba(255,255,255,0.07); color: rgba(255,255,255,0.6);
            text-decoration: none; font-size: 1rem; transition: var(--transition);
        }
        .footer-social a:hover { background: var(--primary); color: #fff; transform: translateY(-2px); }
        .footer-divider { border-color: rgba(255,255,255,0.08); margin: 2rem 0 1.5rem; }

        .back-to-top {
            position: fixed; bottom: 24px; right: 24px;
            width: 46px; height: 46px; background: var(--accent); color: #fff;
            border-radius: 50%; display: flex; align-items: center; justify-content: center;
            font-size: 1.3rem; opacity: 0; pointer-events: none;
            transition: var(--transition); box-shadow: 0 4px 14px rgba(14, 165, 233, 0.4);
            text-decoration: none; z-index: 99;
        }
        .back-to-top.active { opacity: 1; pointer-events: all; }
        .back-to-top:hover { background: var(--primary); transform: translateY(-3px); }

        .dark-section {
            background: var(--bg-dark); color: rgba(255,255,255,0.9); padding: clamp(4rem,8vw,6rem) 0;
        }
        .dark-section .bento-card { background: rgba(255,255,255,0.03); border-color: rgba(255,255,255,0.08); color: rgba(255,255,255,0.9); }
        .dark-section .bento-card:hover { background: rgba(255,255,255,0.06); border-color: rgba(14, 165, 233, 0.5); }
        .dark-section .card-icon { background: rgba(14, 165, 233, 0.15); color: var(--accent); }
        .dark-section .bento-card:hover .card-icon { background: var(--accent); color: #fff; }
        .dark-section .check-list li { color: rgba(255,255,255,0.6); }
        .dark-section .check-list li i { color: var(--accent); }
        .dark-section .mf-box { background: rgba(255,255,255,0.04); border-color: rgba(255,255,255,0.08); }
        .dark-section .mf-box:hover { background: rgba(255,255,255,0.09); border-color: var(--accent); }
        .dark-section .text-muted { color: rgba(255,255,255,0.5) !important; }
        .dark-section .grade-calc { background: rgba(255,255,255,0.04); border-color: rgba(255,255,255,0.1); }
        .dark-section .grade-result { background: rgba(29, 78, 216, 0.2); }
        .dark-section .badge-pill { background: rgba(255,255,255,0.07); border-color: rgba(255,255,255,0.1); color: rgba(255,255,255,0.8); }
        .dark-section .role-card { background: rgba(255,255,255,0.04); border-color: rgba(255,255,255,0.08); }
        .dark-section .role-card:hover { background: rgba(255,255,255,0.09); border-color: var(--accent); }

        @media (max-width: 768px) {
            .hero { text-align: center; }
            .hero-badge { margin: 0 auto 1.8rem; }
            .hero-lead { margin: 0 auto 2.4rem; }
            .hero-stats { justify-content: center; }
            .hero-img-wrap { margin-top: 3rem; }
            .d-flex.gap-3 { justify-content: center; }
            .hero-img-wrap::before { inset: -0.8rem; }
        }
        @media (max-width: 480px) {
            .back-to-top { bottom: 16px; right: 16px; width: 42px; height: 42px; }
            .hero h1 { font-size: clamp(2.2rem,10vw,3rem); }
            .bento-card { padding: 1.2rem; }
            .chart-container { height: 220px; }
        }

        .live-dot {
            display: inline-block; width: 8px; height: 8px;
            background: #22c55e; border-radius: 50%;
            animation: pulse-dot 1.5s ease-in-out infinite;
        }
        @keyframes pulse-dot { 0%,100%{box-shadow:0 0 0 0 rgba(34,197,94,0.4)} 50%{box-shadow:0 0 0 6px rgba(34,197,94,0)} }
        .display-section { background: #fff; }
        .text-gradient {
            background: linear-gradient(135deg, var(--primary), var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
        }
        .number-chip {
            display: inline-flex; align-items: center; justify-content: center;
            width: 28px; height: 28px; border-radius: 8px;
            background: var(--primary-light); color: var(--primary);
            font-family: 'Syne', sans-serif; font-weight: 800; font-size: 0.78rem; flex-shrink: 0;
        }
        .dark-section .number-chip { background: rgba(14, 165, 233, 0.15); color: var(--accent); }
        .overflow-hidden { overflow: hidden; }
    </style>
</head>
<body>

<a href="#main-content" class="skip-link">Skip to main content</a>
<canvas id="meshCanvas" aria-hidden="true"></canvas>
<div class="gradient-overlay" aria-hidden="true"></div>
<a href="#" class="back-to-top" id="backToTop" aria-label="Back to top"><i class="bi bi-arrow-up-short"></i></a>

<nav class="navbar navbar-expand-lg fixed-top" id="mainNav" aria-label="Main navigation">
    <div class="container">
        <a class="navbar-brand d-flex align-items-center gap-2" href="#">
            <span class="brand">Hiolin<span style="-webkit-text-fill-color:var(--accent)">.</span></span>
        </a>
        <button class="navbar-toggler border-0 shadow-none p-1" type="button"
            data-bs-toggle="collapse" data-bs-target="#navbarMain"
            aria-controls="navbarMain" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarMain">
            <ul class="navbar-nav mx-auto mb-2 mb-lg-0 gap-1">
                <li class="nav-item"><a class="nav-link" href="#home">Overview</a></li>
                <li class="nav-item"><a class="nav-link" href="#attendance">Attendance</a></li>
                <li class="nav-item"><a class="nav-link" href="#academic">Academic</a></li>
                <li class="nav-item"><a class="nav-link" href="#tools">Tools</a></li>
                <li class="nav-item"><a class="nav-link" href="#governance">Governance</a></li>
                <li class="nav-item"><a class="nav-link" href="#contact">Contact</a></li>
            </ul>
            <div class="d-flex mt-3 mt-lg-0 gap-2">
                <a href="login.php" class="btn btn-portal px-4"><i class="bi bi-shield-lock me-2"></i>Login</a>
            </div>
        </div>
    </div>
</nav>

<main id="main-content">

<section id="home" class="hero overflow-hidden">
    <div class="container">
        <div class="row align-items-center g-5">
            <div class="col-lg-6" data-aos="fade-up">
                <div class="hero-badge">
                    <i class="bi bi-cpu-fill"></i> Hiolin Academic Ecosystem v2
                </div>
                <h1>
                    <span class="typewriter" id="typewriter">Intelligence.</span><br>
                    <span>Secured.</span>
                </h1>
                <p class="hero-lead">The definitive academic portal integrating multi‑factor biometric attendance, algorithmic grading, gamified achievement, peer knowledge sharing, and real‑time risk analytics — all in one clean interface.</p>
                <div class="d-flex flex-wrap gap-3">
                    <a href="login.php" class="btn btn-portal px-4">Login to Portal <i class="bi bi-arrow-right ms-2"></i></a>
                    <a href="#attendance" class="btn btn-outline-gold">Explore the 14 Modules</a>
                </div>
                <div class="hero-stats">
                    <div class="stat-item">
                        <div class="stat-num">14</div>
                        <div class="stat-label">Core Modules</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-num">3</div>
                        <div class="stat-label">Verification Layers</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-num">3</div>
                        <div class="stat-label">Role Tiers</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-num">0</div>
                        <div class="stat-label">Photos Stored</div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6" data-aos="fade-left" data-aos-delay="200">
                <div class="hero-img-wrap">
                    <img src="https://images.unsplash.com/photo-1614850523459-c2f4c699c52e?auto=format&fit=crop&w=2670&q=80"
                        alt="Abstract blue digital tech rendering"
                        class="hero-img" loading="lazy">
                </div>
            </div>
        </div>
    </div>
</section>

<section id="attendance" class="py-5 display-section border-top">
    <div class="container py-4 overflow-hidden">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag">🔐 Modules 1-2: Security</span>
            <h2 class="display-6 fw-bold">Multi‑Factor Smart Attendance</h2>
            <p class="text-muted mx-auto" style="max-width:560px">Three-layer verification prevents proxy attendance — RFID, Geofencing, and Face Recognition work together.</p>
        </div>

        <div class="bento-grid">
            <div class="bento-card bento-large" data-aos="fade-up" data-tilt>
                <div class="d-flex align-items-start gap-3 mb-4 flex-wrap">
                    <div class="card-icon"><i class="bi bi-fingerprint"></i></div>
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="number-chip">1</span>
                            <h4 class="card-title mb-0">Multi‑Factor Smart Attendance</h4>
                        </div>
                        <p class="text-muted mb-0" style="font-size:0.9rem">Biometric + location + hardware: three independent checks must all pass.</p>
                    </div>
                </div>
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-3">
                        <div class="mf-box">
                            <h6><i class="bi bi-credit-card-2-front me-2 text-primary"></i>RFID Logging</h6>
                            <ul class="check-list list-unstyled">
                                <li><i class="bi bi-check-circle-fill"></i>Assigned RFID cards</li>
                                <li><i class="bi bi-check-circle-fill"></i>Fast tap-based logging</li>
                                <li><i class="bi bi-check-circle-fill"></i>No internet dependency</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="mf-box">
                            <h6><i class="bi bi-geo-alt me-2 text-primary"></i>Geofencing</h6>
                            <ul class="check-list list-unstyled">
                                <li><i class="bi bi-check-circle-fill"></i>Approved radius lock</li>
                                <li><i class="bi bi-check-circle-fill"></i>Prevents remote proxy</li>
                                <li><i class="bi bi-check-circle-fill"></i>Location validation required</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="mf-box">
                            <h6><i class="bi bi-person-bounding-box me-2 text-primary"></i>Face Verification</h6>
                            <ul class="check-list list-unstyled">
                                <li><i class="bi bi-check-circle-fill"></i>face-api.js (SSD Mobilenet V1)</li>
                                <li><i class="bi bi-check-circle-fill"></i>128D descriptor (≈ 0.55 match)</li>
                                <li><i class="bi bi-check-circle-fill"></i>Selfies NOT stored (Private)</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="mf-box">
                            <h6><i class="bi bi-shield-exclamation me-2 text-primary"></i>Manual Override</h6>
                            <ul class="check-list list-unstyled">
                                <li><i class="bi bi-check-circle-fill"></i>Triggers on verification fails</li>
                                <li><i class="bi bi-check-circle-fill"></i>Automatic teacher request</li>
                                <li><i class="bi bi-check-circle-fill"></i>Fully auditable correction</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bento-card bento-large" data-aos="fade-up" data-aos-delay="100" data-tilt>
                <div class="row align-items-center">
                    <div class="col-lg-7">
                        <div class="card-icon"><i class="bi bi-graph-up-arrow"></i></div>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="number-chip">2</span>
                            <h4 class="card-title mb-0">Attendance Intelligence & Analytics</h4>
                        </div>
                        <p class="text-muted" style="font-size:0.88rem">Behavioral analytics engine monitoring student patterns, schedule overrides, and custom event labels.</p>
                        <ul class="check-list list-unstyled mt-3 mb-4">
                            <li><i class="bi bi-check-circle-fill"></i>History tracking & at-risk identification</li>
                            <li><i class="bi bi-check-circle-fill"></i>Real-time teacher monitoring dashboard</li>
                            <li><i class="bi bi-check-circle-fill"></i>Schedule override handling</li>
                        </ul>
                        <div class="badge-strip mt-0">
                            <span class="badge-pill">Label: Regular</span>
                            <span class="badge-pill">Label: Override</span>
                            <span class="badge-pill">Label: Make-up</span>
                            <span class="badge-pill">Label: Cancelled</span>
                        </div>
                    </div>
                    <div class="col-lg-5 mt-4 mt-lg-0">
                        <img src="https://images.unsplash.com/photo-1555949963-ff9fe0c870eb?auto=format&fit=crop&w=800&q=80" alt="Security Dashboard" class="img-fluid rounded-4 object-fit-cover shadow-sm" style="height: 240px; width: 100%;">
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="academic" class="py-5 dark-section">
    <div class="container py-4 overflow-hidden">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag gold">📚 Modules 3-4: Academic Engine</span>
            <h2 class="display-6 fw-bold text-white">Grading & Goal Planning</h2>
            <p style="color:rgba(255,255,255,0.5); max-width:520px; margin:0 auto">Component-based grading with transparent computation and reverse-calculation goal targeting.</p>
        </div>

        <div class="bento-grid">
            <div class="bento-card bento-medium" data-aos="fade-right" data-tilt>
                <div class="card-icon"><i class="bi bi-calculator"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">3</span>
                    <h4 class="card-title mb-0">Academic Grading System</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Component-based engine with real-time running grade and registrar-ready reports.</p>
                <ul class="check-list list-unstyled mb-4">
                    <li><i class="bi bi-check-circle-fill"></i>Multiple weighted components & score inputs</li>
                    <li><i class="bi bi-check-circle-fill"></i>Excused absence exclusion & validation</li>
                    <li><i class="bi bi-check-circle-fill"></i>Real-time computation with transparent drill-down</li>
                    <li><i class="bi bi-check-circle-fill"></i>Generates Report of Ratings (ROR)</li>
                </ul>
                <img src="https://images.unsplash.com/photo-1554224155-6726b3ff858f?auto=format&fit=crop&w=600&q=80" alt="Academic Data" class="img-fluid rounded-4 object-fit-cover opacity-75" style="height: 140px; width: 100%;">
            </div>

            <div class="bento-card bento-medium" data-aos="fade-left" data-aos-delay="150" data-tilt>
                <div class="card-icon"><i class="bi bi-bullseye"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">4</span>
                    <h4 class="card-title mb-0">Target Grade Goal Planner</h4>
                </div>
                <p class="text-muted mb-1" style="font-size:0.88rem">Reverse grade computation — set your "Target Final Grade" and let the system calculate feasibility.</p>
                <div class="grade-calc">
                    <label class="form-label">Target Final Grade: <strong id="gradeValue" style="color:var(--accent)">90</strong>%</label>
                    <input type="range" class="form-range" id="gradeSlider" min="60" max="100" value="90" step="1" aria-label="Target grade slider">
                    <div class="grade-result mt-2">
                        <span class="label">Required on remaining components</span>
                        <span class="value" id="requiredScore">85%</span>
                    </div>
                    <div id="achievabilityMsg" class="mt-2 text-center" style="font-size:0.8rem; color: var(--accent)">✅ This goal is achievable!</div>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="tools" class="py-5 display-section border-top">
    <div class="container py-4 overflow-hidden">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag">🧠 Modules 5-10: Student Tools</span>
            <h2 class="display-6 fw-bold">Productivity & Engagement</h2>
            <p class="text-muted mx-auto" style="max-width:560px">LMS, tasks, gamified achievements, peer sharing, feedback, and campus polling.</p>
        </div>

        <div class="bento-grid">
            <div class="bento-card bento-small" data-aos="fade-up" data-tilt>
                <div class="card-icon"><i class="bi bi-megaphone"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">5</span>
                    <h4 class="card-title mb-0">Announcement & Assignment</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Modern LMS-style module with deadlines, rich text, and a dual comment system.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Teacher announcements & file uploads</li>
                    <li><i class="bi bi-check-circle-fill"></i>Due date enforcement</li>
                    <li><i class="bi bi-check-circle-fill"></i>Public & private comments</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-up" data-aos-delay="100" data-tilt>
                <div class="card-icon"><i class="bi bi-check2-square"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">6</span>
                    <h4 class="card-title mb-0">Personal To‑Do List</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">A private workspace coexisting with official school assignments.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Add private personal tasks</li>
                    <li><i class="bi bi-check-circle-fill"></i>Manage non-school reminders</li>
                    <li><i class="bi bi-check-circle-fill"></i>Organize study responsibilities</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-up" data-aos-delay="150" data-tilt>
                <div class="card-icon"><i class="bi bi-trophy"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">7</span>
                    <h4 class="card-title mb-0">Achievement Badges</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Gamified motivation driving consistency and active engagement.</p>
                <div class="badge-strip">
                    <span class="badge-pill">🏆 High Achiever ≥90%</span>
                    <span class="badge-pill">⏰ Clockwork 100%</span>
                    <span class="badge-pill">📚 Task Master</span>
                    <span class="badge-pill">🎯 On the Rise</span>
                </div>
            </div>

            <div class="bento-card bento-small" data-aos="fade-up" data-aos-delay="200" data-tilt>
                <div class="card-icon"><i class="bi bi-chat-heart"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">8</span>
                    <h4 class="card-title mb-0">Student Feedback</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Evaluate subjects to support institutional teaching improvement.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Rate subjects and teaching</li>
                    <li><i class="bi bi-check-circle-fill"></i>Submit constructive feedback</li>
                    <li><i class="bi bi-check-circle-fill"></i>Choose anonymous or identified</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-up" data-aos-delay="250" data-tilt>
                <div class="card-icon"><i class="bi bi-people"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">9</span>
                    <h4 class="card-title mb-0">Peer Reviewers</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">A section-locked feed where students securely upload and share study materials.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Restricted to enrolled subjects</li>
                    <li><i class="bi bi-check-circle-fill"></i>Tagged by student and section IDs</li>
                    <li><i class="bi bi-check-circle-fill"></i>Card-style feed with "time-ago"</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-up" data-aos-delay="300" data-tilt>
                <div class="card-icon"><i class="bi bi-ui-radios"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">10</span>
                    <h4 class="card-title mb-0">Voting & Polling</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Supports participatory classroom decisions and awards.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Teacher-created polls</li>
                    <li><i class="bi bi-check-circle-fill"></i>Predefined nominee options</li>
                    <li><i class="bi bi-check-circle-fill"></i>"Abstain / None" support</li>
                </ul>
            </div>
        </div>
    </div>
</section>

<section id="governance" class="py-5 dark-section">
    <div class="container py-4 overflow-hidden">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag gold">👥 Modules 11-14: Administration</span>
            <h2 class="display-6 fw-bold text-white">Governance, Security & Analytics</h2>
            <p style="color:rgba(255,255,255,0.5); max-width:560px; margin:0 auto">Comprehensive role control, system notifications, analytics, and device validation layers.</p>
        </div>

        <div class="bento-grid">
            <div class="bento-card bento-large" data-aos="fade-right" data-tilt>
                <div class="card-icon"><i class="bi bi-diagram-3"></i></div>
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="number-chip">11</span>
                    <h4 class="card-title mb-0">Role-Based Access & Governance</h4>
                </div>
                <div class="row g-2">
                    <div class="col-md-4">
                        <div class="role-card">
                            <span class="role-badge admin"><i class="bi bi-shield-fill me-1"></i>Admin</span>
                            <ul class="check-list list-unstyled mb-0">
                                <li><i class="bi bi-check-circle-fill"></i>Teacher account approval</li>
                                <li><i class="bi bi-check-circle-fill"></i>Academic structure management</li>
                                <li><i class="bi bi-check-circle-fill"></i>SMTP & Policy governance</li>
                                <li><i class="bi bi-check-circle-fill"></i>Subject limits & capacity control</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="role-card">
                            <span class="role-badge teacher"><i class="bi bi-person-video3 me-1"></i>Teacher</span>
                            <ul class="check-list list-unstyled mb-0">
                                <li><i class="bi bi-check-circle-fill"></i>Manage classes & enrollments</li>
                                <li><i class="bi bi-check-circle-fill"></i>Attendance & Grade encoding</li>
                                <li><i class="bi bi-check-circle-fill"></i>Announcements & Overrides</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="role-card">
                            <span class="role-badge student"><i class="bi bi-mortarboard me-1"></i>Student</span>
                            <ul class="check-list list-unstyled mb-0">
                                <li><i class="bi bi-check-circle-fill"></i>Track attendance & grades</li>
                                <li><i class="bi bi-check-circle-fill"></i>Academic planning & tasks</li>
                                <li><i class="bi bi-check-circle-fill"></i>Feedback, knowledge & voting</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="bento-card bento-small" data-aos="fade-left" data-aos-delay="100" data-tilt>
                <div class="card-icon"><i class="bi bi-bar-chart-steps"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">12</span>
                    <h4 class="card-title mb-0">Analytics Dashboards</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Data insights implemented for Students and Teachers, offering performance visibility.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Attendance insights</li>
                    <li><i class="bi bi-check-circle-fill"></i>Grade trends</li>
                    <li><i class="bi bi-check-circle-fill"></i>(Admin analytics planned)</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-left" data-aos-delay="150" data-tilt>
                <div class="card-icon"><i class="bi bi-bell"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">13</span>
                    <h4 class="card-title mb-0">Notification System</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Instant communication bridging physical events to digital alerts.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Email attendance confirmation</li>
                    <li><i class="bi bi-check-circle-fill"></i>Teacher approval notifications</li>
                    <li><i class="bi bi-check-circle-fill"></i>Crucial system alerts</li>
                </ul>
            </div>

            <div class="bento-card bento-small" data-aos="fade-left" data-aos-delay="200" data-tilt>
                <div class="card-icon"><i class="bi bi-lock"></i></div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="number-chip">14</span>
                    <h4 class="card-title mb-0">Account Security</h4>
                </div>
                <p class="text-muted mb-3" style="font-size:0.88rem">Enterprise-grade protections ensuring data integrity across workflows.</p>
                <ul class="check-list list-unstyled">
                    <li><i class="bi bi-check-circle-fill"></i>Forgot password functionality</li>
                    <li><i class="bi bi-check-circle-fill"></i>Device & session validation</li>
                    <li><i class="bi bi-check-circle-fill"></i>Audit-ready workflows</li>
                </ul>
            </div>
        </div>
    </div>
</section>

<section id="activity" class="py-5 display-section border-top">
    <div class="container py-4 overflow-hidden">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag">⚡ Live Audit Trails</span>
            <h2 class="display-6 fw-bold">System Activity Pulse</h2>
            <p class="text-muted">Real‑time system interactions — click any feed item for details.</p>
        </div>

        <div class="row g-4">
            <div class="col-lg-7" data-aos="fade-right">
                <div class="pulse-card">
                    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
                        <h5 class="mb-0 fw-bold">Global Requests (24h)</h5>
                        <span class="badge-pill"><span class="live-dot me-1"></span>Live data</span>
                    </div>
                    <div class="chart-container">
                        <canvas id="auditChart" aria-label="24-hour system load chart"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-lg-5" data-aos="fade-left" data-aos-delay="150">
                <div class="pulse-card">
                    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                        <h5 class="mb-0 fw-bold">Live Audit Feed</h5>
                        <span class="live-dot" role="status" aria-label="Feed is live"></span>
                    </div>
                    <div class="feed-container" id="liveFeed" aria-live="polite" aria-label="Live audit events"></div>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="demo" class="py-5" style="background:#f8fafc;">
    <div class="container py-4">
        <div class="text-center mb-5" data-aos="fade-up">
            <span class="section-tag">▶ See It In Action</span>
            <h2 class="display-6 fw-bold">Platform Walkthrough</h2>
            <p class="text-muted">A comprehensive overview of attendance and modular grading.</p>
        </div>
        <div class="row justify-content-center g-4">
            <div class="col-lg-6" data-aos="zoom-in-up">
                <div class="reel-wrap h-100">
                    <video class="player" playsinline controls data-poster="https://images.unsplash.com/photo-1551288049-bebda4e38f71?w=1200">
                        <source src="https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-576p.mp4" type="video/mp4">
                    </video>
                </div>
            </div>
            <div class="col-lg-6" data-aos="zoom-in-up" data-aos-delay="150">
                <div class="reel-wrap h-100">
                    <video class="player" playsinline controls data-poster="https://images.unsplash.com/photo-1516321318423-f06f85e504b3?w=1200">
                        <source src="https://cdn.plyr.io/static/demo/View_From_A_Blue_Moon_Trailer-576p.mp4" type="video/mp4">
                    </video>
                </div>
            </div>
        </div>
    </div>
</section>

<section id="contact" class="py-5 display-section border-top">
    <div class="container py-4">
        <div class="bento-card p-4 p-md-5" data-aos="fade-up">
            <div class="row g-5 align-items-start">
                <div class="col-lg-5">
                    <span class="section-tag mb-3 d-inline-block">Get in Touch</span>
                    <h3 class="fw-bold mb-3">Let's integrate<br><span class="text-gradient">your institution.</span></h3>
                    <p class="text-muted mb-4" style="font-size:0.95rem">Interested in source code, custom implementation, face-api mechanics, or the full academic suite?</p>
                    <a href="mailto:joeanmarkhiolin@gmail.com" class="contact-link">
                        <div class="contact-link-icon"><i class="bi bi-envelope-fill"></i></div>
                        <div>
                            <div style="font-size:0.75rem; color:var(--text-muted); font-weight:600; text-transform:uppercase; letter-spacing:0.04em">Email</div>
                            <div style="font-weight:600">joeanmarkhiolin@gmail.com</div>
                        </div>
                    </a>
                    <a href="#" class="contact-link">
                        <div class="contact-link-icon"><i class="bi bi-linkedin"></i></div>
                        <div>
                            <div style="font-size:0.75rem; color:var(--text-muted); font-weight:600; text-transform:uppercase; letter-spacing:0.04em">LinkedIn</div>
                            <div style="font-weight:600">/in/joeanmarkhiolin</div>
                        </div>
                    </a>
                    <a href="https://github.com/Hjoemarc" class="contact-link">
                        <div class="contact-link-icon"><i class="bi bi-github"></i></div>
                        <div>
                            <div style="font-size:0.75rem; color:var(--text-muted); font-weight:600; text-transform:uppercase; letter-spacing:0.04em">GitHub</div>
                            <div style="font-weight:600">/Hjoemarc</div>
                        </div>
                    </a>
                </div>
                <div class="col-lg-6 ms-lg-auto">
                    <div class="bg-light p-4 rounded-4 border">
                        <h5 class="fw-bold mb-4">Send a Message</h5>
                        <form id="contactForm" novalidate>
                            <div class="mb-3">
                                <label for="from_name" class="form-label">Full Name</label>
                                <input type="text" class="form-control" id="from_name" placeholder="Your name" required>
                                <div class="invalid-feedback">Name is required.</div>
                            </div>
                            <div class="mb-3">
                                <label for="reply_to" class="form-label">Email Address</label>
                                <input type="email" class="form-control" id="reply_to" placeholder="you@example.com" required>
                                <div class="invalid-feedback">A valid email is required.</div>
                            </div>
                            <div class="mb-4">
                                <label for="message" class="form-label">Message</label>
                                <textarea class="form-control" id="message" rows="4" placeholder="Tell me about your project..." required></textarea>
                                <div class="invalid-feedback">Message cannot be empty.</div>
                            </div>
                            <button type="submit" class="btn btn-portal w-100 py-3" id="submitBtn">
                                Send Message <i class="bi bi-send ms-2"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

</main>

<footer>
    <div class="container">
        <div class="row g-4 align-items-start">
            <div class="col-md-4">
                <div class="footer-brand">Hiolin<span style="-webkit-text-fill-color:var(--accent)">.</span></div>
                <p style="font-size:0.85rem; color:rgba(255,255,255,0.4); line-height:1.6;">Full-stack architect · Hiolin Academic Suite<br>Multi-factor Attendance · AI Grading · LMS</p>
            </div>
            <div class="col-md-4">
                <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.08em; color:rgba(255,255,255,0.35); font-weight:700; margin-bottom:1rem">Navigation</div>
                <div class="d-flex flex-column gap-2">
                    <a href="#attendance" class="footer-link">Attendance System</a>
                    <a href="#academic" class="footer-link">Academic Engine</a>
                    <a href="#tools" class="footer-link">Student Tools</a>
                    <a href="#governance" class="footer-link">Governance</a>
                    <a href="#contact" class="footer-link">Contact</a>
                </div>
            </div>
            <div class="col-md-4">
                <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:0.08em; color:rgba(255,255,255,0.35); font-weight:700; margin-bottom:1rem">Connect</div>
                <div class="footer-social d-flex gap-2 mb-3">
                    <a href="#" aria-label="LinkedIn"><i class="bi bi-linkedin"></i></a>
                    <a href="https://github.com/Hjoemarc" aria-label="GitHub"><i class="bi bi-github"></i></a>
                    <a href="mailto:joeanmarkhiolin@gmail.com" aria-label="Email"><i class="bi bi-envelope"></i></a>
                </div>
                <div class="d-flex gap-2">
                    <a href="login.php" class="btn btn-outline-gold btn-sm px-3" style="color: #fff;">Login</a>
                </div>
            </div>
        </div>
        <hr class="footer-divider">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
            <span style="font-size:0.82rem">© 2026 Joean Mark Hiolin · All rights reserved.</span>
            <span style="font-size:0.82rem; color:rgba(255,255,255,0.3)">Built with ❤️ for academic innovation</span>
        </div>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/@emailjs/browser@3/dist/email.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="https://cdn.plyr.io/3.7.8/plyr.js"></script>

<script>
(function() {
    'use strict';

    // AOS
    AOS.init({ duration: 750, once: true, offset: 40, easing: 'ease-out-cubic' });

    // Navbar scroll + active sections
    const nav = document.getElementById('mainNav');
    const backBtn = document.getElementById('backToTop');
    const sections = document.querySelectorAll('section[id]');
    const navLinks = document.querySelectorAll('.nav-link');

    window.addEventListener('scroll', () => {
        nav.classList.toggle('navbar-scrolled', window.scrollY > 40);
        backBtn.classList.toggle('active', window.scrollY > 700);
    }, { passive: true });

    const secObserver = new IntersectionObserver((entries) => {
        entries.forEach(e => {
            if (e.isIntersecting) {
                const id = e.target.getAttribute('id');
                navLinks.forEach(l => {
                    l.classList.remove('active');
                    if (l.getAttribute('href') === `#${id}`) l.classList.add('active');
                });
            }
        });
    }, { threshold: 0.3, rootMargin: '0px 0px -120px 0px' });
    sections.forEach(s => secObserver.observe(s));

    // Close mobile menu on link click
    const collapse = document.getElementById('navbarMain');
    navLinks.forEach(l => l.addEventListener('click', () => {
        if (collapse.classList.contains('show')) bootstrap.Collapse.getOrCreateInstance(collapse).hide();
    }));

    // Typewriter
    const phrases = ['Intelligence.', 'Secured.', 'Adaptive.', 'Precise.', 'Dynamic.'];
    let phraseIdx = 0;
    const typeEl = document.getElementById('typewriter');
    setInterval(() => {
        phraseIdx = (phraseIdx + 1) % phrases.length;
        typeEl.style.opacity = '0';
        setTimeout(() => { typeEl.textContent = phrases[phraseIdx]; typeEl.style.opacity = '1'; }, 150);
    }, 3000);

    // Grade Planner Calculator
    const slider = document.getElementById('gradeSlider');
    const gradeVal = document.getElementById('gradeValue');
    const reqScore = document.getElementById('requiredScore');
    const achieveMsg = document.getElementById('achievabilityMsg');

    function updateGrade() {
        const target = parseInt(slider.value);
        gradeVal.textContent = target;
        let req = Math.round((target * 3 - 75 * 2)); 
        req = Math.max(0, Math.min(100, req));
        reqScore.textContent = req + '%';
        if (req <= 100) {
            achieveMsg.style.color = 'var(--accent)';
            achieveMsg.textContent = req <= 85 ? '✅ This goal is achievable!' : req <= 95 ? '⚠️ Challenging but possible.' : '🔥 You\'ll need to ace it!';
        }
    }
    if (slider) { slider.addEventListener('input', updateGrade); updateGrade(); }

    // Tilt effect
    document.querySelectorAll('[data-tilt]').forEach(card => {
        card.addEventListener('mousemove', e => {
            const r = card.getBoundingClientRect();
            const x = e.clientX - r.left, y = e.clientY - r.top;
            const cx = r.width / 2, cy = r.height / 2;
            const rX = (y - cy) / 18, rY = (cx - x) / 18;
            card.style.transform = `perspective(900px) rotateX(${rX}deg) rotateY(${rY}deg) scale3d(1.015,1.015,1.015)`;
            card.style.setProperty('--x', x + 'px');
            card.style.setProperty('--y', y + 'px');
        });
        card.addEventListener('mouseleave', () => { card.style.transform = ''; });
    });

    // Live Feed
    const feedData = [
        { msg: "Face verification passed: Student matched (0.48 distance)", icon: "bi-person-bounding-box", bg: "bg-success" },
        { msg: "Clocked 'Present' — ITPC 106, verified via RFID + face + geofence", icon: "bi-geo-alt-fill", bg: "bg-primary" },
        { msg: "Geofence rejection: Student 1,556m outside approved radius", icon: "bi-shield-x", bg: "bg-danger" },
        { msg: "Grade breakdown viewed — ITCC 105 running: 87.4%", icon: "bi-bar-chart-line", bg: "bg-info" },
        { msg: "Excused absence filed for ITPC 106", icon: "bi-file-earmark-medical", bg: "bg-warning text-dark" },
        { msg: "New announcement posted: 'ERD submission guidelines'", icon: "bi-megaphone-fill", bg: "bg-secondary" },
        { msg: "Face Override requested (3 consecutive verification fails)", icon: "bi-exclamation-triangle-fill", bg: "bg-danger" },
        { msg: "Achievement unlocked: 🏆 High Achiever — avg ≥ 90%", icon: "bi-trophy-fill", bg: "bg-warning text-dark" },
        { msg: "Peer reviewer uploaded: 'Midterm Reviewer.pdf' — ITCC 105", icon: "bi-people-fill", bg: "bg-info" },
        { msg: "Student feedback submitted anonymously for ITPC 106", icon: "bi-chat-heart-fill", bg: "bg-success" },
        { msg: "Target grade set: 92% — required remaining: 88%", icon: "bi-bullseye", bg: "bg-primary" },
    ];
    const feedEl = document.getElementById('liveFeed');
    let fIdx = 0;
    function addFeed() {
        const d = feedData[fIdx % feedData.length];
        const el = document.createElement('div');
        el.className = 'feed-item';
        el.setAttribute('role', 'button');
        el.setAttribute('tabindex', '0');
        el.innerHTML = `
            <div class="feed-icon ${d.bg} text-white"><i class="bi ${d.icon}"></i></div>
            <div style="min-width:0">
                <div class="feed-text">${d.msg}</div>
                <div class="feed-time">Just now</div>
            </div>`;
        el.addEventListener('click', () => Swal.fire({
            title: 'Audit Detail', text: d.msg + ' — Full log available in the admin panel.',
            icon: 'info', confirmButtonColor: '#1d4ed8', confirmButtonText: 'Close'
        }));
        el.addEventListener('keydown', e => { if (e.key === 'Enter') el.click(); });
        feedEl.prepend(el);
        feedEl.querySelectorAll('.feed-time').forEach((t, i) => { if (i > 0) t.textContent = `${i * 2} min ago`; });
        if (feedEl.children.length > 7) feedEl.lastElementChild.remove();
        fIdx++;
    }
    for (let i = 0; i < 5; i++) addFeed();
    setInterval(addFeed, 4500);

    // Chart
    const ctx = document.getElementById('auditChart').getContext('2d');
    const grad = ctx.createLinearGradient(0, 0, 0, 350);
    grad.addColorStop(0, 'rgba(29, 78, 216, 0.28)');
    grad.addColorStop(1, 'rgba(29, 78, 216, 0)');
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: ['00:00','03:00','06:00','09:00','12:00','15:00','18:00','21:00','Now'],
            datasets: [{
                label: 'System Load',
                data: [32, 95, 580, 1020, 1340, 1180, 870, 390, 240],
                borderColor: '#1d4ed8', backgroundColor: grad,
                borderWidth: 2.5, pointBackgroundColor: '#0ea5e9',
                pointBorderColor: '#fff', pointBorderWidth: 2,
                pointRadius: 5, fill: true, tension: 0.45
            }]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { font: { size: 11 }, color: '#64748b' } },
                y: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { font: { size: 11 }, color: '#64748b' } }
            }
        }
    });

    // Canvas mesh
    const canvas = document.getElementById('meshCanvas');
    const ctxM = canvas.getContext('2d');
    let W, H;
    function resize() {
        W = canvas.width = window.innerWidth;
        H = canvas.height = window.innerHeight;
    }
    resize();
    window.addEventListener('resize', resize, { passive: true });

    const particles = Array.from({ length: 90 }, (_, i) => ({
        x: Math.random() * (W || 1200), y: Math.random() * (H || 800),
        r: Math.random() * 2 + 0.5,
        vx: (Math.random() - 0.5) * 0.18, vy: (Math.random() - 0.5) * 0.18,
        c: i % 3 === 0 ? '#1d4ed8' : '#0ea5e9'
    }));

    function drawMesh() {
        ctxM.clearRect(0, 0, W, H);
        particles.forEach(p => {
            p.x += p.vx; p.y += p.vy;
            if (p.x < 0 || p.x > W) p.vx *= -1;
            if (p.y < 0 || p.y > H) p.vy *= -1;
            ctxM.beginPath();
            ctxM.arc(p.x, p.y, p.r, 0, Math.PI * 2);
            ctxM.fillStyle = p.c; ctxM.globalAlpha = 0.25; ctxM.fill();
            particles.forEach(p2 => {
                const dx = p.x - p2.x, dy = p.y - p2.y;
                const dist = Math.sqrt(dx * dx + dy * dy);
                if (dist < 90) {
                    ctxM.beginPath();
                    ctxM.strokeStyle = p.c; ctxM.globalAlpha = 0.05;
                    ctxM.lineWidth = 0.5;
                    ctxM.moveTo(p.x, p.y); ctxM.lineTo(p2.x, p2.y);
                    ctxM.stroke();
                }
            });
        });
        requestAnimationFrame(drawMesh);
    }
    drawMesh();

    // Plyr for multiple instances
    try {
        const players = Array.from(document.querySelectorAll('.player')).map(p => new Plyr(p, { controls: ['play','progress','current-time','mute','volume','fullscreen'] }));
    } catch(e) {}

    // EmailJS Contact Form
    try {
        emailjs.init("dtxIcGVN4JRwz_zcC");
    } catch(e) {}
    const form = document.getElementById('contactForm');
    const submitBtn = document.getElementById('submitBtn');
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        if (!form.checkValidity()) { form.classList.add('was-validated'); return; }
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Sending...';
        submitBtn.disabled = true;
        emailjs.send('service_ad6p3qq', 'template_t9bbs89', {
            name: document.getElementById('from_name').value,
            email: document.getElementById('reply_to').value,
            message: document.getElementById('message').value
        }).then(() => {
            Swal.fire({ icon: 'success', title: 'Sent!', text: 'Your message has been received.', confirmButtonColor: '#1d4ed8' });
            form.reset(); form.classList.remove('was-validated');
        }).catch(() => {
            Swal.fire({ icon: 'error', title: 'Oops', text: 'Something went wrong. Please try again.', confirmButtonColor: '#1d4ed8' });
        }).finally(() => {
            submitBtn.innerHTML = 'Send Message <i class="bi bi-send ms-2"></i>';
            submitBtn.disabled = false;
        });
    });

})();
</script>
</body>
</html>