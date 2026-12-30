// Zalo VPN checkout logic (separable from checkout.html design).
// Jude will replace the checkout page design; keep these element IDs/hooks.
      const planNames = { singular: "Singular", family: "Family Pack", business: "Business Pack" };
      async function startCheckout(plan, interval, status) {
        // Hosted Stripe Checkout: pay on Stripe's page, return to this page
        // (?checkout=success) for the automatic device download.
        status.textContent = "Opening Stripe checkout…";
        const apiUrl = window.zaloApiUrl("/api/checkout/session");
        const response = await fetch(apiUrl, {
          method: "POST", credentials: "include",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ plan, interval, device: selectedDevice })
        });
        const result = await response.json().catch(() => ({}));
        if (response.status === 401) { location.href = "account.html"; return; }
        if (!response.ok) throw new Error(result.error || `Checkout failed (${response.status}).`);
        if (!result.url || !result.url.startsWith("https://checkout.stripe.com/")) throw new Error("Stripe did not return a checkout page. Try again.");
        status.textContent = "Taking you to Stripe to pay (test mode — use test card 4242 4242 4242 4242). After payment you come back here for your download.";
        location.href = result.url;
      }
      // One checkout for every plan: Card (Stripe hosted page) or Sham Cash tabs.
      const checkoutPanel = document.querySelector("#checkout-panel");
      const toast = document.querySelector("#toast");
      let toastTimer;
      function showToast(message){ if(!toast) return; toast.textContent=message; toast.hidden=false; clearTimeout(toastTimer); toastTimer=setTimeout(()=>{toast.hidden=true;},5000); }
      const checkoutStatus = document.querySelector("#checkout-status");
      let selectedCheckout = null;
      let checkoutStarted = { card: false, shamcash: false };
      let lastCheckoutButton = null;
      function checkoutSummaryText(plan, interval) {
        const price = { singular: { monthly: "$4.99", annual: "$35.88" }, family: { monthly: "$9.99", annual: "$71.88" }, business: { monthly: "$24.99", annual: "$179.88" } }[plan][interval];
        return `${planNames[plan]} · ${interval === "annual" ? "Yearly" : "Monthly"} · ${price} ${interval === "annual" ? "/ year" : "/ month"}`;
      }
      const DEVICE_KEY = "zalo-vpn-device";
      const deviceDownloads = {
        android: { label: "Android", href: "downloads/zalo-vpn.apk", button: "Download Zalo VPN for Android", note: "Your browser downloads the APK file. Open it, allow install from your browser once, tap Install, then sign in. Early build — servers launching soon." },
        macos: { label: "macOS", href: "VPN-Pro-macOS-arm64.dmg", button: "Download Zalo VPN for macOS", note: "Your browser downloads the DMG file. Open it, drag Zalo VPN into Applications, then sign in. Early build for Apple Silicon — servers launching soon." },
        windows: { label: "Windows", href: "", button: "Windows — Coming soon", note: "The Windows installer is coming soon. Your plan is saved on your account; the download will appear here and in your account." },
        iphone: { label: "iPhone & iPad", href: "", button: "iPhone & iPad — Coming soon", note: "The App Store version is coming soon. Until then open zalovpn.com in Safari and Add to Home Screen. Your plan is saved on your account." }
      };
      let selectedDevice = null;
      try { const saved = localStorage.getItem(DEVICE_KEY); if (deviceDownloads[saved]) selectedDevice = saved; } catch {}
      let currentPayMethod = "card";
      function renderDeviceChoice() {
        document.querySelectorAll('input[name="checkout-device"]').forEach((input) => { input.checked = input.value === selectedDevice; });
        document.querySelector("#shamcash-submit").disabled = !selectedDevice;
        document.querySelector("#shamcash-submit").style.opacity = selectedDevice ? "" : ".55";
      }
      function showDeviceDownload(source) {
        if (!selectedDevice) return;
        const d = deviceDownloads[selectedDevice];
        const box = document.querySelector("#checkout-download");
        const btn = document.querySelector("#checkout-download-button");
        document.querySelector("#checkout-download-title").textContent = source === "shamcash" ? "Payment submitted — get your app" : "Thank you — get your app";
        document.querySelector("#checkout-download-note").textContent =
          (source === "shamcash" ? "Your plan activates after we confirm your Sham Cash payment. " : "")
          + d.note;
        btn.textContent = d.button;
        if (d.href) { btn.href = d.href; btn.setAttribute("download", ""); btn.removeAttribute("aria-disabled"); btn.style.opacity = ""; btn.style.pointerEvents = ""; }
        else { btn.removeAttribute("href"); btn.setAttribute("aria-disabled", "true"); btn.style.opacity = ".55"; btn.style.pointerEvents = "none"; }
        box.hidden = false;
        box.scrollIntoView({ behavior: "smooth", block: "center" });
      }
      document.querySelectorAll('input[name="checkout-device"]').forEach((input) => {
        input.addEventListener("change", () => {
          selectedDevice = input.value;
          try { localStorage.setItem(DEVICE_KEY, selectedDevice); } catch {}
          renderDeviceChoice();
          checkoutStatus.textContent = selectedCheckout ? `${deviceDownloads[selectedDevice].label} selected — after payment your download appears here.` : `${deviceDownloads[selectedDevice].label} selected — now pick your plan above.`;
          updateCheckout(); if (selectedCheckout && !checkoutStarted[currentPayMethod]) selectPayTab(currentPayMethod);
        });
      });
      renderDeviceChoice();
      document.querySelector("#card-pay").addEventListener("click", async () => {
        if (!selectedCheckout) { checkoutStatus.textContent = "Choose a plan above first."; document.querySelector("#plan-choice").scrollIntoView({behavior:"smooth",block:"center"}); return; }
        if (!selectedDevice) { checkoutStatus.textContent = "First pick your device above — Android, iPhone & iPad, macOS, or Windows — then pay."; return; }
        const btn = document.querySelector("#card-pay");
        btn.disabled = true;
        try { await startCheckout(selectedCheckout.plan, selectedCheckout.interval, checkoutStatus); }
        catch (error) { btn.disabled = false; checkoutStatus.textContent = error.message; }
      });
      async function selectPayTab(method, focusTab = false) {
        currentPayMethod = method;
        document.querySelectorAll("[data-pay-tab]").forEach((tab) => {
          const active = tab.dataset.payTab === method;
          tab.setAttribute("aria-selected", String(active));
          tab.tabIndex = active ? 0 : -1;
          if (active && focusTab) tab.focus();
        });
        document.querySelector("#panel-card").hidden = method !== "card";
        document.querySelector("#panel-shamcash").hidden = method !== "shamcash";
        if (!selectedCheckout || checkoutStarted[method]) return;
        if (!selectedDevice) { checkoutStatus.textContent = "First pick your device above — Android, iPhone & iPad, macOS, or Windows — then payment opens."; return; }
        if (method === "card") { checkoutStatus.textContent = "Tap Pay with card on Stripe — you pay on Stripe's page, then come back here for your download."; return; }
        checkoutStarted[method] = true;
        try {
          await startShamCash(selectedCheckout.plan, selectedCheckout.interval, checkoutStatus);
        } catch (error) {
          checkoutStarted[method] = false;
          checkoutStatus.textContent = error.message;
          if (method === "shamcash") document.querySelector("#shamcash-order-details").textContent = "Could not create the Sham Cash order yet. Check you are signed in, then tap the Sham Cash tab again.";
        }
      }

      let shamcashOrder = null;
      function shamcashApiUrl(path) {
        return window.zaloApiUrl(path);
      }
      async function startShamCash(plan, interval, status) {
        status.textContent = "Creating Sham Cash order…";
        const response = await fetch(shamcashApiUrl("/api/shamcash/order"), {
          method: "POST", credentials: "include",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ plan, interval })
        });
        const result = await response.json().catch(() => ({}));
        if (response.status === 401) { location.href = "account.html"; return; }
        if (!response.ok) throw new Error(result.error || `Sham Cash order failed (${response.status}).`);
        shamcashOrder = result.order;
        document.querySelector("#shamcash-order-details").textContent =
          `${result.order.planName} (${result.order.interval}): send exactly ${Number(result.order.amountSyp).toLocaleString()} SYP `
          + `($${result.order.amountDueUsd}) to Sham Cash account ${result.order.merchantAccount}`
          + `${result.order.merchantName ? " (" + result.order.merchantName + ")" : ""}. `
          + `Order ${result.order.orderCode}, expires ${result.order.expiresAt} UTC. ${result.instructions}`;
        status.textContent = "Sham Cash order created — send the exact amount, then submit your transaction ID.";
      }
      document.querySelector("#shamcash-submit").addEventListener("click", async (event) => {
        const status = document.querySelector("#shamcash-status");
        if (!selectedDevice) { status.textContent = "Pick your device above first."; document.querySelector("#device-choice").scrollIntoView({ behavior: "smooth", block: "center" }); return; }
        if (!shamcashOrder) { status.textContent = "Wait for your Sham Cash order details above first."; return; }
        const txId = document.querySelector("#shamcash-transaction-id").value.trim();
        const sender = document.querySelector("#shamcash-sender-number").value.trim();
        if (!txId) { status.textContent = "Enter the transaction ID from Sham Cash first."; document.querySelector("#shamcash-transaction-id").focus(); return; }
        if (!/^[+0-9][0-9\s-]{5,}$/.test(sender)) { status.textContent = "Enter the sender number you paid from."; document.querySelector("#shamcash-sender-number").focus(); return; }
        event.target.disabled = true;
        status.textContent = "Submitting payment…";
        try {
          const response = await fetch(shamcashApiUrl("/api/shamcash/submit"), {
            method: "POST", credentials: "include",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              orderId: shamcashOrder.orderId,
              transactionId: document.querySelector("#shamcash-transaction-id").value.trim(),
              senderNumber: document.querySelector("#shamcash-sender-number").value.trim()
            })
          });
          const result = await response.json().catch(() => ({}));
          if (!response.ok) throw new Error(result.error || `Submit failed (${response.status}).`);
          status.textContent = result.message;
          showDeviceDownload("shamcash");
        } catch (error) { status.textContent = error.message; }
        finally { event.target.disabled = false; }
      });
      // ---- Separate checkout page init: ?plan=&device=&period= ----
      // Asks for whichever of plan/device is missing; pay only opens with both.

      const planQualities = {
        singular: ["1 person · 1 device"],
        family: ["Up to 6 people (including you) · 1 device each"],
        business: ["Up to 20 people (including you) · 1 device each"]
      };
      function renderQualities() {
        const title=document.querySelector("#checkout-qualities-title");
        const list=document.querySelector("#checkout-qualities-list");
        if (!title || !list) return;
        if (!selectedCheckout) {
          title.textContent="What you get";
          list.innerHTML="<li>Pick a plan above to see its qualities.</li>";
          return;
        }
        title.textContent=`What you get — ${planNames[selectedCheckout.plan]}`;
        const items=[...planQualities[selectedCheckout.plan],
          "All server locations included",
          "Automatic best server — nearest and least busy",
          "Points: earn 10 points per $1 paid · 100 points = $1 off",
          "Cancel anytime",
          "Pay by card (Stripe) or Sham Cash",
          selectedDevice ? `Download after pay for your ${deviceDownloads[selectedDevice].label}` : "Download after pay for your chosen device"];
        list.innerHTML=items.map((item)=>`<li>${item}</li>`).join("");
      }
      function updateCheckout() {
        document.querySelectorAll('input[name="checkout-plan"]').forEach((i)=>{ i.checked = !!selectedCheckout && i.value===selectedCheckout.plan; });
        const per=document.querySelector("#checkout-period"); if (per && selectedCheckout) per.value=selectedCheckout.interval;
        document.querySelector("#checkout-title").textContent = selectedCheckout ? `Checkout — ${planNames[selectedCheckout.plan]}` : "Checkout — which plan?";
        document.querySelector("#checkout-summary").textContent = selectedCheckout ? checkoutSummaryText(selectedCheckout.plan, selectedCheckout.interval) : "Pick a plan, then your device, then pay.";
        renderDeviceChoice();
        renderQualities();
      }
      function setPlan(plan, interval) {
        if (!planNames[plan]) return;
        interval = interval === "annual" ? "annual" : "monthly";
        if (!selectedCheckout || selectedCheckout.plan!==plan || selectedCheckout.interval!==interval) {
          selectedCheckout={plan,interval}; checkoutStarted={card:false,shamcash:false}; shamcashOrder=null;
          document.querySelector("#shamcash-order-details").textContent="Creating your Sham Cash order…";
          document.querySelector("#shamcash-status").textContent="";
          document.querySelector("#checkout-download").hidden=true;
        }
        updateCheckout();
        checkoutStatus.textContent = selectedDevice ? "" : "Now pick your device below — then payment opens.";
        selectPayTab(currentPayMethod);
      }
      document.querySelectorAll('input[name="checkout-plan"]').forEach((i)=>i.addEventListener("change",()=>setPlan(i.value, document.querySelector("#checkout-period").value)));
      document.querySelector("#checkout-period").addEventListener("change",(e)=>{ if(selectedCheckout) setPlan(selectedCheckout.plan,e.target.value); });
      document.querySelector("#shamcash-copy")?.addEventListener("click", async () => {
        try { await navigator.clipboard.writeText(document.querySelector("#shamcash-order-details").textContent); showToast("Payment details copied."); }
        catch { showToast("Copy failed — long-press the payment details to copy them."); }
      });
      // Mobile menu
      const menuButton=document.querySelector("#menu-button"), mainNav=document.querySelector("#main-nav");
      menuButton?.addEventListener("click",()=>{ const open=mainNav.classList.toggle("open"); menuButton.setAttribute("aria-expanded",String(open)); });
      mainNav?.querySelectorAll("a").forEach((l)=>l.addEventListener("click",()=>{ mainNav.classList.remove("open"); menuButton.setAttribute("aria-expanded","false"); }));
      (function initFromUrl(){
        const p=new URLSearchParams(location.search);
        const device=p.get("device"); if (deviceDownloads[device]) { selectedDevice=device; try{localStorage.setItem(DEVICE_KEY,device);}catch{} }
        const plan=p.get("plan"), period=p.get("period")||p.get("interval")||"monthly";
        if (planNames[plan]) setPlan(plan,period); else updateCheckout();
        const state=p.get("checkout");
        if (state==="success") {
          document.querySelector("#checkout-title").textContent="Payment done — your download";
          if (selectedDevice) { document.querySelector("#checkout-summary").textContent=`${deviceDownloads[selectedDevice].label} download, ready automatically.`; showDeviceDownload("card"); }
          else checkoutStatus.textContent="Payment done — pick your device above and your download appears.";
        } else if (state==="cancelled") {
          checkoutStatus.textContent="Checkout cancelled — no payment was taken. Pick your plan and device when you are ready.";
        } else if (!planNames[plan] && selectedDevice) {
          checkoutStatus.textContent=`${deviceDownloads[selectedDevice].label} selected — which plan?`;
        } else if (planNames[plan] && !selectedDevice) {
          checkoutStatus.textContent="Which device? Pick it below, then pay — your download appears automatically after payment.";
        }
        if (state) history.replaceState(null,"",location.pathname+location.hash);
      })();

