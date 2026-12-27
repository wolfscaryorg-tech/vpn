/*
 * AllCraft Robot — automated support chat for AllCraft VPN.
 *
 * This is a robot, not a human and not a live agent. Answers come from the
 * built-in knowledge below (simple keyword matching in the browser).
 * There is no external AI API, no API key, and nothing the visitor types
 * is sent anywhere.
 *
 * To edit answers: change the text in SUPPORT_KNOWLEDGE below, then
 * re-upload this file. Keep prices/facts in sync with preview.html.
 */
(function () {
  "use strict";

  var SUPPORT_EMAIL = "support@allcraftstudio.com";

  var SUPPORT_KNOWLEDGE = [
    {
      id: "human",
      keywords: ["human", "real person", "agent", "talk to someone", "customer service", "support team", "email you", "contact"],
      answer:
        "I'm a robot, so I can't connect you to a live person here. " +
        "For a human, email " + SUPPORT_EMAIL + " and the AllCraft VPN team will reply by email."
    },
    {
      id: "cancel",
      keywords: ["cancel", "stop my plan", "stop subscription", "unsubscribe", "end my plan", "turn off renew"],
      answer:
        "You can cancel anytime: sign in, open your account page, and press " +
        "\"Cancel your plan\". Your Premium stays on until the end of the period " +
        "you already paid for, your points stay in your account, and you won't " +
        "be charged again. Changed your mind? Press \"Keep my plan\" to undo it."
    },
    {
      id: "free",
      keywords: ["free plan", "free version", "free vpn", "is it free", "free trial", "ads"],
      answer:
        "Yes, there is a free plan. It really connects, but slower: Frankfurt and " +
        "London locations only, up to 10 Mbps, light ads, 1 device, and no family/business " +
        "seats. Free users also earn 5 points a day (claim them on your account page), " +
        "up to 300 points saved = $3 off your first upgrade."
    },
    {
      id: "points",
      keywords: ["point", "points", "reward", "discount", "loyalty"],
      answer:
        "Points are automatic. Paid plans earn 10 points for every $1 you pay, and " +
        "100 points = $1 off your next renewal or upgrade — we apply them for you and " +
        "you only pay the rest. Free plan users earn 5 points a day, up to 300 saved. " +
        "Points last 12 months."
    },
    {
      id: "seats",
      keywords: ["seat", "invite", "family member", "add people", "add my", "share", "business pack people", "how many people"],
      answer:
        "Family Pack covers up to 6 people and Business Pack up to 20 people, including " +
        "the owner. On your account page, open \"Your people\" and invite each person by " +
        "email. They get an invite email, sign up or sign in with that same email, and " +
        "they're on your plan — each person gets 1 device. Points stay with the owner."
    },
    {
      id: "shamcash",
      keywords: ["sham", "syria", "syp", "syrian", "cash"],
      answer:
        "In Syria you can pay with Sham Cash (شام كاش) — pick your plan and press " +
        "\"Pay with Sham Cash\" to see the exact amount and where to send it. " +
        "Please send the exact amount, or the payment can't be matched automatically. " +
        "Everywhere else, card payment through Stripe works worldwide."
    },
    {
      id: "payment",
      keywords: ["pay", "payment", "card", "stripe", "checkout", "visa", "mastercard", "buy"],
      answer:
        "You pay right here on our website with a card through Stripe — pick a plan " +
        "and the secure card box opens on the page. In Syria, Sham Cash is also " +
        "available. Points you earned are taken off automatically before you're charged."
    },
    {
      id: "download-android",
      keywords: ["android", "apk", "samsung", "galaxy", "google play"],
      answer:
        "For Android, use the Download section on this page to get the AllCraft VPN app " +
        "(APK) and follow the install steps. If the button says coming soon, the " +
        "download isn't uploaded yet — check back soon."
    },
    {
      id: "download-iphone",
      keywords: ["iphone", "ios", "ipad", "app store", "apple"],
      answer:
        "On iPhone, open this site in Safari, tap Share, then \"Add to Home Screen\" " +
        "to install the AllCraft VPN web app. A full App Store app is planned for later."
    },
    {
      id: "download-mac",
      keywords: ["mac", "macos", "imac", "macbook"],
      answer:
        "For macOS, use the Download section on this page: download the .dmg, drag " +
        "AllCraft VPN to Applications, open it, and sign in. If the button says coming " +
        "soon, that build isn't uploaded yet."
    },
    {
      id: "download-windows",
      keywords: ["windows", "pc", "laptop", "exe", "computer"],
      answer:
        "The Windows app is coming soon — the installer is still being finished. " +
        "The Download section on this page will have it as soon as it's ready."
    },
    {
      id: "download",
      keywords: ["download", "install", "app", "get the app"],
      answer:
        "Scroll to the Download section on this page for step-by-step install help: " +
        "Android APK, iPhone \"Add to Home Screen\", macOS .dmg, and Windows coming soon. " +
        "Tell me your device (Android, iPhone, Mac, Windows) and I'll give exact steps."
    },
    {
      id: "locations",
      keywords: ["location", "server", "country", "countries", "frankfurt", "london", "tel aviv", "singapore", "new jersey", "los angeles", "where"],
      answer:
        "AllCraft VPN locations are Frankfurt, London, Tel Aviv, New Jersey, Los Angeles, " +
        "and Singapore — every paid plan includes every location, and the app picks " +
        "the best (nearest, least busy) server for you automatically. Servers are " +
        "launching soon, so connections go live when launch finishes."
    },
    {
      id: "signin",
      keywords: ["sign in", "login", "log in", "google", "facebook", "password", "forgot", "account", "sign up", "register"],
      answer:
        "You can sign in with Google, Facebook, or email + password on the account " +
        "page. Forgot your password? Use \"Forgot password\" there and we'll email " +
        "you a reset link. Still stuck? Email " + SUPPORT_EMAIL + "."
    },
    {
      id: "devices",
      keywords: ["device", "devices", "how many phones", "two phones", "multiple"],
      answer:
        "Each person gets 1 device. Singular is 1 person, Family Pack is up to " +
        "6 people, and Business Pack is up to 20 people — so a Family Pack can " +
        "cover 6 people with 1 device each."
    },
    {
      id: "prices",
      keywords: ["price", "prices", "cost", "how much", "plan", "plans", "singular", "family", "business", "monthly", "yearly", "subscribe", "premium", "upgrade"],
      answer:
        "Our plans: Singular $4.99/month or $35.88/year (1 person). Family Pack " +
        "$9.99/month or $71.88/year (up to 6 people). Business Pack $24.99/month " +
        "or $179.88/year (up to 20 people). Every person gets 1 device, all " +
        "locations are included, and you earn points back on every payment. " +
        "There's also a free plan — ask me about it!"
    },
    {
      id: "speed",
      keywords: ["speed", "fast", "slow", "mbps", "bandwidth"],
      answer:
        "Paid plans get full speed on all 6 locations with automatic best-server " +
        "picking. The free plan is capped at 10 Mbps on Frankfurt and London, " +
        "which is fine for browsing and messaging."
    },
    {
      id: "refund",
      keywords: ["refund", "money back", "chargeback"],
      answer:
        "For refund help, email " + SUPPORT_EMAIL + " from your account email and " +
        "tell us what happened. You can also cancel anytime on your account page " +
        "so you aren't charged again."
    },
    {
      id: "tools",
      keywords: ["3d", "modeling", "modelling", "blender", "sharp3d", "video edit", "edit video", "editor", "website maker", "make a website", "sites", "dashboard", "guide", "how do i use", "allcraft one", "one subscription", "tools", "template", "templates", "build with ai", "ai generator", " ai "],
      answer:
        "AllCraft Studio has four tools: VPN (plans on this page), AllCraft 3D for " +
        "modeling shapes, AllCraft Edit for trimming videos and adding captions, " +
        "and AllCraft Sites for making a simple website. Open them from the " +
        "dashboard (dashboard.html). The step-by-step user guide is guide.html. " +
        "Each tool has one-click templates (like a restaurant website or a 3D car) " +
        "and a Build with AI box: the AllCraft AI generator (built-in) turns a short " +
        "description into a starting point right in your browser — it is a built-in " +
        "parser, not a cloud AI model, and nothing you type is sent anywhere. " +
        "Projects in 3D, Edit and Sites are saved only in your browser. " +
        "AllCraft One — one subscription for everything — comes at launch; " +
        "VPN-only plans stay available too."
    },
    {
      id: "hello",
      keywords: ["hello", "hi", "hey", "salam", "مرحبا"],
      answer:
        "Hello! I'm AllCraft Robot, the automated assistant. Ask me about prices, " +
        "the free plan, points, downloads, cancelling, or server locations."
    },
    {
      id: "thanks",
      keywords: ["thank", "thanks", "great", "awesome", "perfect"],
      answer: "You're welcome! Anything else about AllCraft VPN I can help with?"
    }
  ];

  var FALLBACK =
    "Sorry, I didn't understand that — I'm a robot with built-in answers. " +
    "Try asking about prices, the free plan, points, downloads, or cancelling. " +
    "For anything else, email a human at " + SUPPORT_EMAIL + ".";

  var QUICK_REPLIES = [
    { label: "Prices", question: "How much are the plans?" },
    { label: "Free plan", question: "Tell me about the free plan" },
    { label: "Points", question: "How do points work?" },
    { label: "Cancel", question: "How do I cancel my plan?" },
    { label: "Download", question: "How do I download the app?" },
    { label: "Tools & guide", question: "Tell me about the 3D, Edit and Sites tools and the guide" },
    { label: "Talk to a human", question: "I want to talk to a human" }
  ];

  function normalize(text) {
    return String(text || "").toLowerCase().replace(/[^a-z0-9\u0600-\u06FF ]+/g, " ").replace(/\s+/g, " ").trim();
  }

  function answerQuestion(question) {
    var text = " " + normalize(question) + " ";
    if (!text.trim()) return FALLBACK;
    var best = null;
    var bestScore = 0;
    SUPPORT_KNOWLEDGE.forEach(function (entry) {
      var score = 0;
      entry.keywords.forEach(function (keyword) {
        if (text.indexOf(keyword) !== -1) score += keyword.length;
      });
      if (score > bestScore) {
        bestScore = score;
        best = entry;
      }
    });
    return best ? best.answer : FALLBACK;
  }

  // Allow the answer logic to be unit-tested under Node.
  if (typeof module !== "undefined" && module.exports) {
    module.exports = { answerQuestion: answerQuestion, SUPPORT_KNOWLEDGE: SUPPORT_KNOWLEDGE };
  }
  if (typeof document === "undefined") return;

  var CSS = [
    ".allcraft-robot-btn{position:fixed;right:16px;bottom:calc(16px + env(safe-area-inset-bottom,0px));z-index:9990;",
    "background:#ff922b;color:#17181c;border:0;border-radius:999px;padding:12px 18px;font:700 15px/1.2 system-ui,-apple-system,'Segoe UI',sans-serif;",
    "box-shadow:0 8px 24px rgba(0,0,0,.45);cursor:pointer;display:flex;align-items:center;gap:8px}",
    ".allcraft-robot-btn:hover{background:#ffa94d}.allcraft-robot-btn:focus-visible{outline:3px solid #fff;outline-offset:2px}",
    ".allcraft-robot-panel{position:fixed;right:16px;bottom:calc(76px + env(safe-area-inset-bottom,0px));z-index:9991;",
    "width:min(360px,calc(100vw - 24px));max-height:min(560px,calc(100dvh - 110px));display:flex;flex-direction:column;",
    "background:#17181c;color:#f5f5f5;border:1px solid #34363d;border-radius:18px;overflow:hidden;",
    "box-shadow:0 16px 48px rgba(0,0,0,.55);font:400 15px/1.45 system-ui,-apple-system,'Segoe UI',sans-serif}",
    ".allcraft-robot-panel[hidden]{display:none}",
    ".allcraft-robot-head{background:#1f2126;padding:14px 16px;display:flex;align-items:flex-start;gap:10px;border-bottom:1px solid #34363d}",
    ".allcraft-robot-head h2{margin:0;font-size:16px}.allcraft-robot-head p{margin:2px 0 0;color:#c9cbd1;font-size:13px}",
    ".allcraft-robot-close{margin-left:auto;background:transparent;border:0;color:#f5f5f5;font-size:22px;line-height:1;cursor:pointer;padding:2px 6px;border-radius:8px}",
    ".allcraft-robot-close:focus-visible{outline:3px solid #ff922b;outline-offset:1px}",
    ".allcraft-robot-log{padding:14px;overflow-y:auto;display:flex;flex-direction:column;gap:10px;flex:1}",
    ".allcraft-robot-msg{max-width:88%;padding:10px 12px;border-radius:14px;white-space:pre-wrap;word-break:break-word}",
    ".allcraft-robot-msg.bot{background:#26282f;align-self:flex-start;border-bottom-left-radius:4px}",
    ".allcraft-robot-msg.user{background:#ff922b;color:#17181c;align-self:flex-end;border-bottom-right-radius:4px;font-weight:600}",
    ".allcraft-robot-quick{display:flex;flex-wrap:wrap;gap:8px;padding:0 14px 10px}",
    ".allcraft-robot-quick button{background:#26282f;color:#ffb26b;border:1px solid #ff922b;border-radius:999px;",
    "padding:7px 12px;font:600 13px system-ui,sans-serif;cursor:pointer}",
    ".allcraft-robot-quick button:hover{background:#34363d}.allcraft-robot-quick button:focus-visible{outline:3px solid #ff922b;outline-offset:1px}",
    ".allcraft-robot-form{display:flex;gap:8px;padding:12px;border-top:1px solid #34363d;background:#1f2126}",
    ".allcraft-robot-form input{flex:1;min-width:0;background:#111216;color:#f5f5f5;border:1px solid #43454d;border-radius:12px;padding:11px 12px;font:inherit}",
    ".allcraft-robot-form input:focus{outline:2px solid #ff922b;border-color:#ff922b}",
    ".allcraft-robot-form button{background:#ff922b;color:#17181c;border:0;border-radius:12px;padding:11px 16px;font:700 15px system-ui,sans-serif;cursor:pointer}",
    ".allcraft-robot-form button:focus-visible{outline:3px solid #fff;outline-offset:1px}",
    "@media (max-width:480px){.allcraft-robot-btn{right:12px;padding:11px 15px;font-size:14px}",
    ".allcraft-robot-panel{right:12px;left:12px;width:auto}}"
  ].join("");

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
  }

  function init() {
    if (document.querySelector(".allcraft-robot-btn")) return;

    var style = el("style");
    style.textContent = CSS;
    document.head.appendChild(style);

    var button = el("button", "allcraft-robot-btn", "🤖 Support chat");
    button.type = "button";
    button.setAttribute("aria-label", "Open AllCraft Robot automated support chat");
    button.setAttribute("aria-expanded", "false");
    button.setAttribute("aria-controls", "allcraft-robot-panel");

    var panel = el("section", "allcraft-robot-panel");
    panel.id = "allcraft-robot-panel";
    panel.hidden = true;
    panel.setAttribute("role", "dialog");
    panel.setAttribute("aria-modal", "false");
    panel.setAttribute("aria-labelledby", "allcraft-robot-title");

    var head = el("div", "allcraft-robot-head");
    var headText = el("div");
    var title = el("h2", null, "🤖 AllCraft Robot");
    title.id = "allcraft-robot-title";
    headText.appendChild(title);
    headText.appendChild(el("p", null, "Automated support — I'm a robot, not a live agent."));
    var close = el("button", "allcraft-robot-close", "×");
    close.type = "button";
    close.setAttribute("aria-label", "Close support chat");
    head.appendChild(headText);
    head.appendChild(close);

    var log = el("div", "allcraft-robot-log");
    log.setAttribute("role", "log");
    log.setAttribute("aria-live", "polite");
    log.setAttribute("aria-label", "Support chat messages");

    var quick = el("div", "allcraft-robot-quick");
    quick.setAttribute("aria-label", "Quick questions");

    var form = el("form", "allcraft-robot-form");
    var input = el("input");
    input.type = "text";
    input.placeholder = "Ask about prices, points, downloads…";
    input.setAttribute("aria-label", "Type your question for AllCraft Robot");
    input.autocomplete = "off";
    var send = el("button", null, "Send");
    send.type = "submit";
    form.appendChild(input);
    form.appendChild(send);

    panel.appendChild(head);
    panel.appendChild(log);
    panel.appendChild(quick);
    panel.appendChild(form);
    document.body.appendChild(panel);
    document.body.appendChild(button);

    var greeted = false;

    function addMessage(text, who) {
      var msg = el("div", "allcraft-robot-msg " + who, text);
      log.appendChild(msg);
      log.scrollTop = log.scrollHeight;
      return msg;
    }

    function ask(question) {
      addMessage(question, "user");
      var typing = addMessage("AllCraft Robot is typing…", "bot");
      window.setTimeout(function () {
        typing.textContent = answerQuestion(question);
        log.scrollTop = log.scrollHeight;
      }, 350);
    }

    QUICK_REPLIES.forEach(function (item) {
      var chip = el("button", null, item.label);
      chip.type = "button";
      chip.addEventListener("click", function () { ask(item.question); });
      quick.appendChild(chip);
    });

    function openPanel() {
      panel.hidden = false;
      button.setAttribute("aria-expanded", "true");
      if (!greeted) {
        greeted = true;
        addMessage(
          "Hi! I'm AllCraft Robot 🤖 — automated support, not a human. " +
          "Ask me about prices, the free plan, points, downloads, or cancelling, " +
          "or tap a quick question below.",
          "bot"
        );
      }
      input.focus();
    }

    function closePanel() {
      panel.hidden = true;
      button.setAttribute("aria-expanded", "false");
      button.focus();
    }

    button.addEventListener("click", function () {
      if (panel.hidden) openPanel(); else closePanel();
    });
    close.addEventListener("click", closePanel);
    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && !panel.hidden) closePanel();
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var question = input.value.trim();
      if (!question) return;
      input.value = "";
      ask(question);
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
