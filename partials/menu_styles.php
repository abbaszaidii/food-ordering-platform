<style>
.vmod-ov{position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:400;display:none;align-items:flex-end;justify-content:center}
.vmod-ov.open{display:flex}
.vmod{background:#fff;border-radius:18px 18px 0 0;width:100%;max-width:520px;max-height:92vh;overflow-y:auto;padding:0;display:flex;flex-direction:column}
.vmod-img{height:140px;display:flex;align-items:center;justify-content:center;font-size:70px;background:var(--bg3);position:relative;border-radius:18px 18px 0 0}
.vmod-body{padding:18px 20px 0;flex:1;overflow-y:auto}
.vmod-name{font-size:20px;font-weight:700;margin-bottom:3px}
.vmod-desc{font-size:13px;color:var(--text2);margin-bottom:14px}
.vgrp{margin-bottom:18px}
.vgrp-title{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--text2);margin-bottom:8px;display:flex;align-items:center;gap:6px}
.vreq{background:var(--pl);color:var(--primary);font-size:9px;padding:2px 6px;border-radius:4px;font-weight:700}
.vopt{display:flex;align-items:center;justify-content:space-between;padding:9px 12px;border:1.5px solid var(--border);border-radius:8px;margin-bottom:6px;cursor:pointer;transition:.2s}
.vopt:hover{border-color:var(--primary);background:var(--pl)}
.vopt.selected{border-color:var(--primary);background:var(--pl)}
.vopt input{margin-right:8px;accent-color:var(--primary)}
.vopt-name{font-size:13.5px;font-weight:500}
.vopt-price{font-size:12px;color:var(--primary);font-weight:600}
.vmod-footer{padding:16px 20px;border-top:1px solid var(--border);margin-top:4px;flex-shrink:0;background:#fff}
.qty-row{display:flex;align-items:center;gap:10px;margin-bottom:14px}
.qbig{width:34px;height:34px;border-radius:8px;background:var(--bg3);border:1.5px solid var(--border);display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;cursor:pointer;transition:.2s;color:var(--text)}
.qbig:hover{background:var(--pl);border-color:var(--primary);color:var(--primary)}
.add-cart-btn{flex:1;background:var(--primary);color:#fff;padding:13px;border-radius:9px;font-size:14px;font-weight:700;border:none;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:space-between}
.add-cart-btn:hover{background:var(--pd)}

/* ── Discount bar ─────────────────────────────────────────── */
.disc-bar{background:linear-gradient(90deg,#1A0A00 0%,#2D1000 40%,#1A0A00 100%);padding:0;overflow:hidden}
.disc-bar-inner{max-width:1400px;margin:0 auto;padding:11px 24px;display:flex;align-items:center;justify-content:center;gap:12px;flex-wrap:wrap}
.disc-pill{background:#FFD000;color:#111;font-family:'Lexend',sans-serif;font-size:12px;font-weight:900;padding:4px 12px;border-radius:20px;white-space:nowrap;flex-shrink:0}
.disc-msg{font-family:'Lexend',sans-serif;font-size:13px;font-weight:600;color:#fff}
.disc-msg span{color:#FFD000}

/* ── Cart FAB — centered bottom, pins to right when footer in view ── */
.cart-fab{position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:var(--primary);color:#fff;border:none;border-radius:50px;padding:14px 22px;font-size:14px;font-weight:700;cursor:pointer;box-shadow:0 4px 20px rgba(232,69,10,.35);z-index:100;display:flex;align-items:center;gap:8px;transition:bottom .3s,right .3s,left .3s,transform .3s}
.cart-fab:hover{background:var(--pd);transform:translateX(-50%) translateY(-2px)}
.cart-fab.pinned{bottom:24px;left:auto;right:24px;transform:none;border-radius:50px}
.cart-fab.pinned:hover{transform:translateY(-2px)}
.cart-fab-ct{background:rgba(255,255,255,.25);border-radius:20px;padding:2px 9px;font-size:12px}
.cart-fab-hide{display:none!important}

/* ── Closed banner ─────────────────────────────────────────── */
.closed-banner{background:#a32d2d;color:#fff;text-align:center;padding:11px 16px;font-size:13px;font-weight:600}

/* ── Live open/closed status pill ──────────────────────────── */
.live-status{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:700;padding:5px 10px;border-radius:20px;white-space:nowrap}
.live-status-open{background:var(--greenl);color:var(--green)}
.live-status-closed{background:#FBE7E7;color:#a32d2d}

/* ── Banner carousel ────────────────────────────────────────── */
.banner-carousel{position:relative;overflow:hidden;background:var(--bg3)}
.banner-track{display:flex;transition:transform .5s ease}
.banner-slide{min-width:100%;aspect-ratio:8/3;max-height:450px;background:var(--bg3)}
.banner-slide img{width:100%;height:100%;object-fit:cover;display:block}
.banner-dots{position:absolute;bottom:12px;left:0;right:0;display:flex;justify-content:center;gap:6px}
.banner-dot{width:8px;height:8px;border-radius:50%;background:rgba(255,255,255,.5);cursor:pointer;transition:.2s}
.banner-dot.active{background:#fff;width:22px;border-radius:4px}

/* ── Sticky Categories + Search ────────────────────────── */
.deals-strip{display:none}
.deal-pill{display:inline-flex;align-items:center;flex-wrap:wrap;gap:6px;background:#fff;border:1.5px solid #FFD0A0;border-radius:20px;padding:6px 14px;font-size:12.5px}
.deal-badge{font-weight:700;color:var(--primary)}
.deal-name{font-weight:600;color:var(--text)}
.deal-desc{color:var(--text2);font-size:12px}
.deal-time{background:var(--bg3);color:var(--text3);border-radius:10px;padding:2px 8px;font-size:11px;font-weight:600}
.item-deal-tag{position:absolute;top:6px;left:6px;background:var(--primary);color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:10px;white-space:nowrap}
.cats-wrap{position:sticky;top:56px;z-index:40;background:var(--bg2);border-bottom:1px solid var(--border);display:flex;flex-direction:column;gap:0;padding:0;box-shadow:0 1px 0 rgba(0,0,0,0)}.cats-row2{display:flex;align-items:center;gap:8px;padding:6px var(--pad);width:100%;box-sizing:border-box}
.cats-wrap.stuck{box-shadow:0 4px 12px rgba(0,0,0,.06)}
.cats{padding:0;border-bottom:none;flex:1;display:flex;gap:8px;overflow-x:auto;scroll-behavior:smooth;scrollbar-width:none}
.cats::-webkit-scrollbar{display:none}
.cat-arrow{flex-shrink:0;width:30px;height:30px;border-radius:50%;border:1px solid var(--border);background:#fff;color:var(--text2);font-size:18px;display:none;align-items:center;justify-content:center;cursor:pointer;transition:.2s}
.cat-arrow:hover{border-color:var(--primary);color:var(--primary)}
.cat-arrow.show{display:flex}
.cats-search{display:flex;width:100%;background:var(--bg3);border:none;border-bottom:1px solid var(--border);overflow:hidden;box-sizing:border-box;padding:4px var(--pad)}
.cats-search input{border:none;background:transparent;outline:none;padding:8px 12px;font-size:13px;width:100%;color:var(--text);flex:1}
.cats-search button{background:transparent;border:none;padding:8px 12px;cursor:pointer;color:var(--text2);font-size:13px}

/* cat-tab: styled as button, same look as .cc anchor */
.cat-tab{background:transparent;border:none;cursor:pointer;font-size:13px;font-weight:600;color:var(--text2);padding:6px 14px;border-radius:20px;white-space:nowrap;transition:.2s;font-family:inherit}
.cat-tab.active,.cat-tab:hover{background:var(--pl);color:var(--primary)}

@media (max-width:680px){
  .cats-search input{width:100px}
  .cats-wrap{top:56px;padding:10px var(--pad-mobile)}
  .site-footer{padding:30px var(--pad-mobile) 0}
  .hero{padding:28px var(--pad-mobile)}
}

/* ── Menu grid: 3 per row, horizontal cards (image left, content right) ── */
.mgrid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;padding:18px var(--pad) 24px}
@media (max-width:980px){.mgrid{grid-template-columns:repeat(2,1fr)}}
@media (max-width:640px){.mgrid{grid-template-columns:1fr}}

.fc{display:flex;flex-direction:row;align-items:stretch;border-radius:12px;text-align:left;overflow:hidden;background:var(--bg2);border:1px solid var(--border);box-shadow:0 2px 10px rgba(0,0,0,.07);transition:box-shadow .2s}
.fc:hover{box-shadow:0 4px 18px rgba(0,0,0,.12)}
.fi-img{width:42%;min-width:120px;height:150px;flex-shrink:0;font-size:40px;border-radius:0;display:flex;align-items:center;justify-content:center;background:var(--bg3);position:relative;overflow:hidden}
.fi-img img{width:100%;height:100%;object-fit:cover;display:block;position:absolute;inset:0}
.fb{flex:1;display:flex;flex-direction:column;justify-content:center;padding:14px 16px;text-align:left;min-width:0}
.fn{font-size:15px;font-weight:700;color:var(--text);line-height:1.3;margin-bottom:4px}
.fd{font-size:12.5px;color:var(--text2);display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;line-height:1.5}
.ff{margin-top:10px;display:flex;align-items:center;justify-content:space-between;gap:8px}
.fp{font-size:15px;font-weight:800;color:var(--primary)}
.ftag{font-size:11px;color:var(--text3);margin-top:3px}
.fbadge{position:absolute;top:8px;left:8px;font-size:10px;font-weight:700;padding:3px 8px;border-radius:10px;color:#fff}
.bh{background:#E8450A}.bn{background:#7C3AED}
.add-btn-text{background:var(--primary);color:#fff;border:none;border-radius:8px;padding:8px 14px;font-size:12.5px;font-weight:700;cursor:pointer;transition:.2s;white-space:nowrap;flex-shrink:0}
.add-btn-text:hover{background:var(--pd);transform:translateY(-1px)}
@media (max-width:640px){
  .fi-img{width:130px;min-width:100px;height:130px;font-size:32px}
  .fb{padding:11px 13px}
  .fn{font-size:14px}
}

/* ── Category section + banner ───────────────────────────── */
.cat-section{margin-bottom:8px}
.cat-banner{position:relative;overflow:hidden;min-height:140px;display:flex;flex-direction:column;justify-content:flex-end;border-radius:0}
.cat-banner-overlay{position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.1) 0%,rgba(0,0,0,.55) 100%);z-index:1}
.cat-banner-deco{position:absolute;right:-10px;top:50%;transform:translateY(-50%);font-size:90px;opacity:.08;z-index:1;line-height:1;pointer-events:none}
.cat-banner-content{position:relative;z-index:2;padding:20px 24px 18px}
.cbc-eye{font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:rgba(255,255,255,.7);margin-bottom:4px}
.cbc-title{font-size:26px;font-weight:800;color:#fff;line-height:1.1;font-family:'Lexend',sans-serif}
.cbc-sub{font-size:13px;color:rgba(255,255,255,.75);margin-top:6px}
@media(max-width:640px){
  .cat-banner{min-height:110px}
  .cbc-title{font-size:20px}
  .cat-banner-deco{font-size:60px}
}

/* ── Footer ─────────────────────────────────────────────── */
.site-footer{background:#1C1A17;color:#fff;padding:36px var(--pad) 0;margin-top:30px}
.footer-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:24px;max-width:1100px;margin:0 auto;padding-bottom:24px}
.footer-logo{font-size:18px;font-weight:800;margin-bottom:8px;display:flex;align-items:center;gap:10px}
.footer-logo img{background:#fff;border-radius:6px;padding:4px}
.footer-heading{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:rgba(255,255,255,.5);margin-bottom:8px}
.footer-text{font-size:13px;color:rgba(255,255,255,.75);line-height:1.6}
.footer-desc{font-size:12.5px;color:rgba(255,255,255,.6);line-height:1.6;margin-top:6px}
.footer-socials{display:flex;flex-direction:column;gap:6px}
.footer-social{font-size:13px;color:rgba(255,255,255,.75);text-decoration:none;transition:.2s}
.footer-social:hover{color:#fff}
.footer-bottom{border-top:1px solid rgba(255,255,255,.1);text-align:center;padding:14px;font-size:12px;color:rgba(255,255,255,.4)}

/* ── WhatsApp floating button ──────────────────────────── */
.whatsapp-fab{position:fixed;bottom:24px;left:24px;width:56px;height:56px;background:#25D366;border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 16px rgba(37,211,102,.4);z-index:150;transition:.2s;text-decoration:none;flex-shrink:0}
.whatsapp-fab:hover{transform:scale(1.08)}
.whatsapp-fab svg{display:block;width:28px;height:28px;flex-shrink:0}
@media (max-width:480px){
  .whatsapp-fab{width:48px;height:48px;bottom:calc(var(--bottom-nav-h, 60px) + var(--safe-bottom, 0px) + 12px);left:14px}
  .whatsapp-fab svg{width:24px;height:24px}
  .live-status{font-size:10px;padding:4px 8px}
}
</style>
