/* SENTARI | denari site script: navigation, forms, store acknowledgment */
(function () {
  "use strict";

  /* ---------- Navigation ---------- */
  var menuBtn = document.querySelector(".menu-button");
  var nav = document.getElementById("main-nav");
  if (menuBtn && nav) {
    menuBtn.addEventListener("click", function () {
      var open = nav.classList.toggle("open");
      menuBtn.setAttribute("aria-expanded", open ? "true" : "false");
      menuBtn.textContent = open ? "Close" : "Menu";
    });
  }
  var drops = document.querySelectorAll(".has-dropdown");
  function closeAll(except) {
    drops.forEach(function (li) {
      if (li !== except) {
        li.classList.remove("open");
        var t = li.querySelector(".nav-toggle");
        if (t) t.setAttribute("aria-expanded", "false");
      }
    });
  }
  drops.forEach(function (li) {
    var toggle = li.querySelector(".nav-toggle");
    if (!toggle) return;
    toggle.addEventListener("click", function (e) {
      e.stopPropagation();
      var open = !li.classList.contains("open");
      closeAll(li);
      li.classList.toggle("open", open);
      toggle.setAttribute("aria-expanded", open ? "true" : "false");
    });
  });
  document.addEventListener("click", function (e) {
    if (!e.target.closest(".has-dropdown")) closeAll(null);
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") {
      var openLi = document.querySelector(".has-dropdown.open");
      closeAll(null);
      if (openLi) { var t = openLi.querySelector(".nav-toggle"); if (t) t.focus(); }
    }
  });

  /* ---------- Footer year ---------- */
  var y = document.getElementById("year");
  if (y) y.textContent = new Date().getFullYear();

  /* ---------- Forms (contact, demo, interest, guide) ---------- */
  document.querySelectorAll("form[data-ajax]").forEach(function (form) {
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      var status = form.querySelector(".form-status");
      var btn = form.querySelector("button[type=submit]");
      if (!form.checkValidity()) { form.reportValidity(); return; }
      btn.disabled = true;
      var oldText = btn.textContent;
      btn.textContent = "Sending...";
      fetch(form.action, { method: "POST", body: new FormData(form), headers: { "Accept": "application/json" } })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (d) {
          status.className = "form-status " + (d.ok ? "ok" : "err");
          status.textContent = d.message || (d.ok ? "Thank you. We will be in touch." : "Sorry, something went wrong. Please email hello@sentariconsulting.com.");
          if (d.ok) form.reset();
        })
        .catch(function () {
          status.className = "form-status err";
          status.textContent = "Sorry, we could not send your message. Please email hello@sentariconsulting.com.";
        })
        .finally(function () { btn.disabled = false; btn.textContent = oldText; });
    });
  });

  /* ---------- Store: pre-checkout acknowledgment ----------
     STORE_MODE "preview": buttons open the acknowledgment step but no payment is taken.
     STORE_MODE "sandbox" or "live": after acceptance is recorded, Paddle checkout opens
     with the acceptance ID passed as custom data. Live needs Pamela's written authorization. */
  var STORE = window.SENTARI_STORE || { mode: "preview", paddleToken: "", environment: "sandbox", prices: {} };
  var dialog = document.getElementById("ack-dialog");
  if (!dialog) return;
  if (STORE.mode !== "preview" && STORE.paddleToken) {
    var ps = document.createElement("script");
    ps.src = "https://cdn.paddle.com/paddle/v2/paddle.js";
    ps.onload = function () {
      if (STORE.environment === "sandbox") window.Paddle.Environment.set("sandbox");
      window.Paddle.Initialize({
        token: STORE.paddleToken,
        eventCallback: function (ev) {
          if (ev && ev.name === "checkout.completed" && ev.data && ev.data.transaction_id) {
            setTimeout(function () { window.location.href = "/thank-you.html?txn=" + encodeURIComponent(ev.data.transaction_id); }, 1500);
          }
        }
      });
    };
    document.head.appendChild(ps);
  }
  var boxes = dialog.querySelectorAll("input[type=checkbox][data-required]");
  var go = dialog.querySelector("[data-ack-continue]");
  var nameEl = dialog.querySelector("[data-ack-product]");
  var msg = dialog.querySelector(".form-status");
  var current = null;

  function refresh() {
    var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
    go.disabled = !all;
  }
  boxes.forEach(function (b) { b.addEventListener("change", refresh); });

  document.querySelectorAll("[data-buy]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      current = { sku: btn.getAttribute("data-buy"), name: btn.getAttribute("data-name") };
      nameEl.textContent = current.name;
      boxes.forEach(function (b) { b.checked = false; });
      msg.className = "form-status"; msg.textContent = "";
      refresh();
      dialog.showModal();
    });
  });
  dialog.querySelectorAll("[data-ack-cancel]").forEach(function (b) {
    b.addEventListener("click", function () { dialog.close(); });
  });

  go.addEventListener("click", function () {
    var fd = new FormData();
    fd.append("sku", current.sku);
    boxes.forEach(function (b) { fd.append(b.name, b.checked ? "yes" : "no"); });
    fd.append("policy_versions", dialog.getAttribute("data-policy-versions"));
    go.disabled = true;
    fetch("/php/accept.php", { method: "POST", body: fd, headers: { "Accept": "application/json" } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error("not recorded");
        if (STORE.mode === "preview" || !window.Paddle || !STORE.prices[current.sku]) {
          msg.className = "form-status ok";
          msg.textContent = "Thank you. Your acknowledgment was recorded (reference " + d.acceptance_id + "). The online store is not open yet, so no payment was taken.";
          return;
        }
        dialog.close();
        window.Paddle.Checkout.open({
          items: [{ priceId: STORE.prices[current.sku], quantity: 1 }],
          customData: { acceptance_id: d.acceptance_id, sku: current.sku, policy_versions: dialog.getAttribute("data-policy-versions") }
        });
      })
      .catch(function () {
        msg.className = "form-status err";
        msg.textContent = "We could not record your acknowledgment. Please try again or email hello@sentariconsulting.com.";
        refresh();
      });
  });
})();
