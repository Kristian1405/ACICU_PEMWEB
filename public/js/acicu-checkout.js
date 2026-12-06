/* =========================
   FILE: acicu-checkout.js
   Cart + Pre-Order + Pembayaran + Status Pesanan

   Cart (keranjang) disimpan di localStorage. Status pesanan TIDAK dibaca
   dari localStorage: halaman status mengambil data aktual dari endpoint
   /acicu/status/{order} yang membaca Cloud Firestore di server.
   ========================= */

(function () {
  "use strict";

  const CART_KEY = "acicu_cart_v1";
  const ORDER_KEY = "acicu_order_v1";

  /* ---------- Safe localStorage helpers ---------- */
  function safeRead(key, fallback) {
    try {
      const raw = window.localStorage.getItem(key);
      if (!raw) return fallback;
      const parsed = JSON.parse(raw);
      return parsed == null ? fallback : parsed;
    } catch (e) {
      return fallback;
    }
  }

  function safeWrite(key, value) {
    try {
      window.localStorage.setItem(key, JSON.stringify(value));
    } catch (e) {
      /* storage penuh / diblokir - abaikan dengan aman */
    }
  }

  /* ---------- Formatting ---------- */
  function formatRupiah(num) {
    const n = Number(num) || 0;
    return "Rp" + n.toLocaleString("id-ID");
  }

  /* Format waktu ke zona Asia/Jakarta (WIB) */
  function formatWIB(date) {
    const d = date instanceof Date ? date : new Date(date);
    if (isNaN(d.getTime())) return "-";
    try {
      return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "2-digit",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
      }).format(d) + " WIB";
    } catch (e) {
      return d.toLocaleString("id-ID");
    }
  }

  function formatJamWIB(date) {
    const d = date instanceof Date ? date : new Date(date);
    if (isNaN(d.getTime())) return "-";
    try {
      return new Intl.DateTimeFormat("id-ID", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
      }).format(d) + " WIB";
    } catch (e) {
      return "-";
    }
  }

  /* ---------- Cart ---------- */
  const Cart = {
    get() {
      const data = safeRead(CART_KEY, []);
      return Array.isArray(data) ? data : [];
    },
    save(items) {
      safeWrite(CART_KEY, items);
    },
    add(item) {
      const items = Cart.get();
      const existing = items.find((i) => i.id === item.id && i.variant === (item.variant || ""));
      if (existing) {
        existing.qty += item.qty || 1;
      } else {
        items.push({
          id: item.id,
          name: item.name,
          price: Number(item.price) || 0,
          image: item.image || "",
          variant: item.variant || "",
          qty: item.qty || 1,
        });
      }
      Cart.save(items);
      return items;
    },
    updateQty(id, variant, delta) {
      const items = Cart.get();
      const it = items.find((i) => i.id === id && i.variant === (variant || ""));
      if (!it) return items;
      it.qty += delta;
      if (it.qty < 1) it.qty = 1;
      Cart.save(items);
      return items;
    },
    remove(id, variant) {
      const items = Cart.get().filter((i) => !(i.id === id && i.variant === (variant || "")));
      Cart.save(items);
      return items;
    },
    clear() {
      Cart.save([]);
    },
    count() {
      return Cart.get().reduce((sum, i) => sum + (Number(i.qty) || 0), 0);
    },
    subtotal() {
      return Cart.get().reduce((sum, i) => sum + (Number(i.price) || 0) * (Number(i.qty) || 0), 0);
    },
  };

  /* ---------- Order store ---------- */
  const Order = {
    current() {
      const o = safeRead(ORDER_KEY, null);
      return o && typeof o === "object" ? o : null;
    },
    save(order) {
      safeWrite(ORDER_KEY, order);
    },
    clear() {
      try {
        window.localStorage.removeItem(ORDER_KEY);
      } catch (e) {
        /* ignore */
      }
    },
  };

  /* ID pesanan acak yang sulit ditebak (bukan nomor urut 4 digit), agar
     customer tidak bisa menebak/melihat pesanan milik orang lain. */
  function generateOrderId() {
    const alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
    const bytes = new Uint8Array(10);

    if (window.crypto && typeof window.crypto.getRandomValues === "function") {
      window.crypto.getRandomValues(bytes);
    } else {
      for (let i = 0; i < bytes.length; i++) {
        bytes[i] = Math.floor(Math.random() * 256);
      }
    }

    let code = "";
    for (let i = 0; i < bytes.length; i++) {
      code += alphabet.charAt(bytes[i] % alphabet.length);
    }
    return "PO-" + code;
  }

  /* Hitung jadwal persiapan dapur = 2 jam sebelum slot pengantaran */
  function computeKitchenSchedule(slot) {
    const map = { "11:00": "09:00", "15:00": "13:00" };
    return map[slot] || "-";
  }

  /* ---------- Render helpers ---------- */
  function renderCartPanel() {
    const body = document.getElementById("cartBody");
    const footer = document.getElementById("cartFooter");
    const subtotalEl = document.getElementById("cartSubtotal");
    if (!body) return;

    const items = Cart.get();

    if (items.length === 0) {
      body.innerHTML =
        '<div class="cart-empty">' +
        '<i class="fa-solid fa-cart-shopping"></i>' +
        "<p>Keranjang masih kosong</p>" +
        '<span>Yuk pilih camilan favoritmu di menu!</span>' +
        "</div>";
      if (footer) footer.style.display = "none";
      updateBadge();
      return;
    }

    let html = "";
    items.forEach(function (i) {
      const key = i.id + "|" + (i.variant || "");
      html +=
        '<div class="cart-item" data-key="' + key + '">' +
        '<img src="' + i.image + '" alt="' + i.name + '" class="cart-item-img" />' +
        '<div class="cart-item-info">' +
        '<h4>' + i.name + "</h4>" +
        (i.variant ? '<span class="cart-item-variant">' + i.variant + "</span>" : "") +
        '<span class="cart-item-price">' + formatRupiah(i.price) + "</span>" +
        '<div class="cart-item-qty">' +
        '<button class="qty-btn" data-action="dec" data-id="' + i.id + '" data-variant="' + (i.variant || "") + '">-</button>' +
        '<span class="qty-val">' + i.qty + "</span>" +
        '<button class="qty-btn" data-action="inc" data-id="' + i.id + '" data-variant="' + (i.variant || "") + '">+</button>' +
        "</div>" +
        "</div>" +
        '<button class="cart-item-remove" data-action="remove" data-id="' + i.id + '" data-variant="' + (i.variant || "") + '">' +
        '<i class="fa-solid fa-trash"></i>' +
        "</button>" +
        '<div class="cart-item-line">' + formatRupiah(i.price * i.qty) + "</div>" +
        "</div>";
    });

    body.innerHTML = html;
    if (footer) footer.style.display = "block";
    if (subtotalEl) subtotalEl.textContent = formatRupiah(Cart.subtotal());
    updateBadge();
  }

  function updateBadge() {
    const badge = document.getElementById("cartBadge");
    if (!badge) return;
    const c = Cart.count();
    if (c > 0) {
      badge.textContent = c;
      badge.style.display = "flex";
    } else {
      badge.style.display = "none";
    }
  }

  function openCart() {
    const panel = document.getElementById("cartPanel");
    const overlay = document.getElementById("cartOverlay");
    if (panel) panel.classList.add("open");
    if (overlay) overlay.classList.add("open");
  }

  function closeCart() {
    const panel = document.getElementById("cartPanel");
    const overlay = document.getElementById("cartOverlay");
    if (panel) panel.classList.remove("open");
    if (overlay) overlay.classList.remove("open");
  }

  /* ---------- Cart page wiring ---------- */
  function initCartUI() {
    const cartToggle = document.getElementById("cartToggle");
    const cartClose = document.getElementById("cartClose");
    const overlay = document.getElementById("cartOverlay");
    const cartBody = document.getElementById("cartBody");

    if (cartToggle) cartToggle.addEventListener("click", openCart);
    if (cartClose) cartClose.addEventListener("click", closeCart);
    if (overlay) overlay.addEventListener("click", closeCart);

    if (cartBody) {
      cartBody.addEventListener("click", function (e) {
        const btn = e.target.closest("button[data-action]");
        if (!btn) return;
        const action = btn.getAttribute("data-action");
        const id = btn.getAttribute("data-id");
        const variant = btn.getAttribute("data-variant") || "";
        if (action === "inc") Cart.updateQty(id, variant, 1);
        else if (action === "dec") Cart.updateQty(id, variant, -1);
        else if (action === "remove") Cart.remove(id, variant);
        renderCartPanel();
      });
    }

    document.querySelectorAll(".add-to-cart").forEach(function (btn) {
      btn.addEventListener("click", function () {
        Cart.add({
          id: btn.getAttribute("data-id"),
          name: btn.getAttribute("data-name"),
          price: btn.getAttribute("data-price"),
          image: btn.getAttribute("data-image"),
          variant: btn.getAttribute("data-variant") || "",
          qty: 1,
        });
        renderCartPanel();
        openCart();

        const orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Ditambahkan';
        btn.classList.add("added");
        btn.disabled = true;
        setTimeout(function () {
          btn.innerHTML = orig;
          btn.classList.remove("added");
          btn.disabled = false;
        }, 900);
      });
    });

    renderCartPanel();
    updateBadge();
  }

  /* ---------- Pre-Order page ---------- */
  function initPreorder() {
    const form = document.getElementById("preorderForm");
    const summaryEl = document.getElementById("orderSummary");
    const subtotalEl = document.getElementById("summarySubtotal");
    const totalEl = document.getElementById("summaryTotal");
    const btnSubmit = document.getElementById("btnSubmitOrder");

    const items = Cart.get();

    if (items.length === 0) {
      if (summaryEl) {
        summaryEl.innerHTML =
          '<div class="cart-empty small">' +
          '<i class="fa-solid fa-cart-shopping"></i>' +
          "<p>Belum ada item</p>" +
          '<span>Tambahkan camilan dari menu terlebih dahulu.</span>' +
          "</div>";
      }
      if (btnSubmit) {
        btnSubmit.disabled = true;
        btnSubmit.textContent = "Keranjang Kosong";
      }
      return;
    }

    let html = "";
    items.forEach(function (i) {
      html +=
        '<div class="summary-item">' +
        '<img src="' + i.image + '" alt="' + i.name + '" />' +
        '<div class="summary-item-info">' +
        "<h4>" + i.name + "</h4>" +
        (i.variant ? '<span class="summary-item-variant">' + i.variant + "</span>" : "") +
        '<span class="summary-item-qty">' + i.qty + " x " + formatRupiah(i.price) + "</span>" +
        "</div>" +
        '<span class="summary-item-line">' + formatRupiah(i.price * i.qty) + "</span>" +
        "</div>";
    });
    if (summaryEl) summaryEl.innerHTML = html;

    const subtotal = Cart.subtotal();
    if (subtotalEl) subtotalEl.textContent = formatRupiah(subtotal);
    if (totalEl) totalEl.textContent = formatRupiah(subtotal);

    /* Validasi form */
    function clearErrors() {
      ["errNama", "errWa", "errAlamat", "errTanggal", "errSlot"].forEach(function (id) {
        const el = document.getElementById(id);
        if (el) el.textContent = "";
      });
      form.classList.remove("has-errors");
    }

    function validate() {
      clearErrors();
      let ok = true;
      const nama = document.getElementById("nama");
      const wa = document.getElementById("whatsapp");
      const alamat = document.getElementById("alamat");
      const tanggal = document.getElementById("tanggal");
      const slot = document.getElementById("slot");

      if (!nama.value.trim()) {
        document.getElementById("errNama").textContent = "Nama wajib diisi.";
        ok = false;
      }
      const waVal = wa.value.replace(/\s|-/g, "");
      if (!waVal || !/^(0|62|\+62)\d{8,13}$/.test(waVal)) {
        document.getElementById("errWa").textContent = "Nomor WhatsApp tidak valid.";
        ok = false;
      }
      if (!alamat.value.trim() || alamat.value.trim().length < 8) {
        document.getElementById("errAlamat").textContent = "Alamat wajib diisi (minimal 8 karakter).";
        ok = false;
      }
      if (!tanggal.value) {
        document.getElementById("errTanggal").textContent = "Tanggal wajib dipilih.";
        ok = false;
      }
      if (!slot.value) {
        document.getElementById("errSlot").textContent = "Slot pengantaran wajib dipilih.";
        ok = false;
      }
      return ok;
    }

    /* Default tanggal = hari ini */
    const tgl = document.getElementById("tanggal");
    if (tgl && !tgl.value) {
      const now = new Date();
      const y = now.getFullYear();
      const m = String(now.getMonth() + 1).padStart(2, "0");
      const d = String(now.getDate()).padStart(2, "0");
      tgl.min = y + "-" + m + "-" + d;
    }

    if (btnSubmit) {
      btnSubmit.addEventListener("click", function () {
        if (!validate()) {
          const firstErr = form.querySelector(".error-msg:not(:empty)");
          if (firstErr) firstErr.scrollIntoView({ behavior: "smooth", block: "center" });
          return;
        }

        btnSubmit.disabled = true;
        btnSubmit.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Memproses...';

        const order = {
          id: generateOrderId(),
          items: Cart.get(),
          subtotal: subtotal,
          ongkir: 0,
          total: subtotal,
          recipient: {
            nama: document.getElementById("nama").value.trim(),
            whatsapp: document.getElementById("whatsapp").value.trim(),
            alamat: document.getElementById("alamat").value.trim(),
            catatan: document.getElementById("catatan").value.trim(),
          },
          delivery: {
            tanggal: document.getElementById("tanggal").value,
            slot: document.getElementById("slot").value,
          },
          kitchenSchedule: computeKitchenSchedule(document.getElementById("slot").value),
          orderedAt: new Date().toISOString(),
          paymentStatus: "menunggu",
        };

        Order.save(order);

        function goToPayment() {
          Cart.clear();
          window.location.href = "/acicu/pembayaran";
        }

        /* Simpan pesanan ke Cloud Firestore; lanjut hanya setelah tersimpan,
           karena server membaca pesanan ini saat membuat transaksi QRIS. */
        if (window.AcicuFirestore && window.AcicuFirestore.enabled) {
          window.AcicuFirestore.saveOrder(order).then(function (ok) {
            if (ok) {
              goToPayment();
              return;
            }
            btnSubmit.disabled = false;
            btnSubmit.innerHTML = "Lanjut ke Pembayaran";
            alert("Pesanan gagal disimpan. Periksa koneksi internet lalu coba lagi.");
          });
        } else {
          setTimeout(goToPayment, 500);
        }
      });
    }
  }

  /* ---------- Payment page ---------- */
  function initPayment() {
    const order = Order.current();

    if (!order) {
      window.location.href = "/acicu/pre-order";
      return;
    }

    const idEl = document.getElementById("payOrderId");
    if (idEl) idEl.textContent = order.id;

    const summaryEl = document.getElementById("payOrderSummary");
    if (summaryEl) summaryEl.innerHTML = renderItemsHtml(order.items);

    const totalEl = document.getElementById("payTotal");
    if (totalEl) totalEl.textContent = formatRupiah(order.total);

    const recipEl = document.getElementById("payRecipient");
    if (recipEl) {
      recipEl.innerHTML =
        "<p><strong>" + order.recipient.nama + "</strong></p>" +
        "<p>" + order.recipient.whatsapp + "</p>" +
        "<p>" + order.recipient.alamat + "</p>" +
        "<p><i class='fa-solid fa-calendar'></i> " + formatTanggalIndo(order.delivery.tanggal) +
        " &middot; Slot " + order.delivery.slot + " WIB</p>";
    }

    document.querySelectorAll(".payment-method").forEach(function (label) {
      label.addEventListener("click", function () {
        document.querySelectorAll(".payment-method").forEach((l) => l.classList.remove("selected"));
        label.classList.add("selected");
      });
    });

    const statusEl = document.getElementById("paymentStatus");
    const actionsEl = document.getElementById("paymentActions");
    const resultEl = document.getElementById("paymentResult");

    /* Apakah pembayaran QRIS Midtrans aktif (Client Key terisi)? */
    const live = !!(
      window.ACICU_CONFIG &&
      window.ACICU_CONFIG.midtrans &&
      window.ACICU_CONFIG.midtrans.clientKey
    );

    function finish(status, message) {
      order.paymentStatus = status;
      Order.save(order);

      if (actionsEl) actionsEl.style.display = "none";
      if (statusEl) statusEl.style.display = "none";
      if (resultEl) {
        resultEl.style.display = "block";
        if (status === "berhasil") {
          resultEl.innerHTML =
            '<div class="result-box success">' +
            '<i class="fa-solid fa-circle-check"></i>' +
            "<h3>Pembayaran Berhasil</h3>" +
            "<p>Status pembayaran akan diverifikasi otomatis oleh sistem.</p>" +
            '<a href="/acicu/status?order=' + encodeURIComponent(order.id) + '" class="btn-submit" style="display:block;text-align:center;text-decoration:none;margin-top:12px;">Lihat Status Pesanan</a>' +
            "</div>";
        } else if (status === "menunggu") {
          resultEl.innerHTML =
            '<div class="result-box pending">' +
            '<i class="fa-solid fa-clock"></i>' +
            "<h3>Menunggu Pembayaran</h3>" +
            "<p>Selesaikan pembayaran QRIS. Status diperbarui otomatis setelah pembayaran diterima.</p>" +
            '<a href="/acicu/status?order=' + encodeURIComponent(order.id) + '" class="btn-submit" style="display:block;text-align:center;text-decoration:none;margin-top:12px;">Lihat Status Pesanan</a>' +
            "</div>";
        } else {
          resultEl.innerHTML =
            '<div class="result-box failed">' +
            '<i class="fa-solid fa-circle-xmark"></i>' +
            "<h3>Pembayaran Gagal / Dibatalkan</h3>" +
            "<p>" + (message ? String(message) : "Pesanan tidak diproses. Kamu bisa mencoba lagi dari formulir.") + "</p>" +
            '<a href="/acicu/pre-order" class="btn-back" style="display:block;text-align:center;text-decoration:none;margin-top:12px;">Coba Lagi</a>' +
            "</div>";
        }
      }
    }

    const btnSuccess = document.getElementById("btnPaySuccess");
    const btnFail = document.getElementById("btnPayFail");
    if (btnSuccess) btnSuccess.addEventListener("click", () => finish("berhasil"));
    if (btnFail) btnFail.addEventListener("click", () => finish("gagal"));

    /* Pembayaran QRIS otomatis via Midtrans Snap (bila dikonfigurasi). */
    if (window.AcicuMidtrans) {
      window.AcicuMidtrans.init(order, finish);
    }
  }

  /* ---------- Status page ---------- */
  const FULFILLMENT_META = {
    baru: { label: "Pesanan Diterima", cls: "pending", icon: "fa-clock" },
    diproses: { label: "Sedang Diproses", cls: "info", icon: "fa-utensils" },
    dikirim: { label: "Sedang Dikirim", cls: "info", icon: "fa-truck-fast" },
    selesai: { label: "Selesai", cls: "success", icon: "fa-circle-check" },
    dibatalkan: { label: "Dibatalkan", cls: "failed", icon: "fa-circle-xmark" },
  };

  const PAYMENT_META = {
    menunggu: { label: "Menunggu Pembayaran", cls: "pending", icon: "fa-clock" },
    menunggu_pembayaran: { label: "Menunggu Pembayaran", cls: "pending", icon: "fa-clock" },
    lunas: { label: "Pembayaran Berhasil", cls: "success", icon: "fa-circle-check" },
    berhasil: { label: "Pembayaran Berhasil", cls: "success", icon: "fa-circle-check" },
    gagal: { label: "Pembayaran Gagal", cls: "failed", icon: "fa-circle-xmark" },
    refund: { label: "Pembayaran Dikembalikan", cls: "info", icon: "fa-rotate-left" },
  };

  function escapeHtml(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function renderStatusItems(items) {
    if (!Array.isArray(items) || items.length === 0) {
      return '<p class="timeline-note">Tidak ada rincian produk.</p>';
    }

    return items
      .map(function (item) {
        const name = escapeHtml(item.name || "Produk");
        const variant = item.variant
          ? '<span class="summary-item-variant">' + escapeHtml(item.variant) + "</span>"
          : "";
        const qty = Number(item.qty) || 0;
        const price = Number(item.price) || 0;
        const image = item.image
          ? '<img src="' + escapeHtml(item.image) + '" alt="' + name + '" />'
          : "";

        return (
          '<div class="summary-item">' +
          image +
          '<div class="summary-item-info">' +
          "<h4>" + name + "</h4>" +
          variant +
          '<span class="summary-item-qty">' + qty + " x " + formatRupiah(price) + "</span>" +
          "</div>" +
          '<span class="summary-item-line">' + formatRupiah(price * qty) + "</span>" +
          "</div>"
        );
      })
      .join("");
  }

  function statusBadge(meta) {
    return (
      '<div class="status-badge ' + meta.cls + '">' +
      '<i class="fa-solid ' + meta.icon + '"></i> ' + escapeHtml(meta.label) +
      "</div>"
    );
  }

  function showStatusToast(message) {
    const el = document.getElementById("statusToast");
    if (!el) return;
    el.textContent = message;
    el.hidden = false;
    el.classList.add("show");
    window.clearTimeout(showStatusToast._timer);
    showStatusToast._timer = window.setTimeout(function () {
      el.classList.remove("show");
      el.hidden = true;
    }, 3200);
  }

  function timelineRowState(step) {
    const state = ["done", "next", "pending", "failed"].indexOf(step.state) >= 0
      ? step.state
      : "pending";
    const icon = state === "done" ? "check"
      : state === "failed" ? "xmark"
      : state === "next" ? "arrow-right"
      : "circle";

    let description;
    if (step.at) {
      description = formatWIB(step.at);
    } else if (state === "next") {
      description = "Proses berikutnya";
    } else if (state === "pending") {
      description = "Belum diproses";
    } else if (state === "failed") {
      description = "Tidak dilanjutkan";
    } else {
      description = "Selesai";
    }

    if (step.note) {
      description += (description ? " · " : "") + step.note;
    }

    return (
      '<div class="timeline-row timeline-row--' + state + '">' +
      '<span class="timeline-dot"><i class="fa-solid fa-' + icon + '"></i></span>' +
      '<div class="timeline-content"><strong>' + escapeHtml(step.label || "Status") +
      "</strong><span>" + escapeHtml(description) + "</span></div>" +
      "</div>"
    );
  }

  function renderStatusTimeline(data) {
    const tl = document.getElementById("statusTimeline");
    if (!tl) return;

    const timeline = Array.isArray(data.timeline) ? data.timeline : [];
    let note = "Riwayat ini mengikuti status pesanan yang tersimpan di server.";
    if (data.updatedAt) {
      note += " Terakhir diperbarui " + formatWIB(data.updatedAt) + ".";
    }

    let html =
      '<h3><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Pesanan</h3>' +
      '<p class="timeline-note">' + escapeHtml(note) + "</p>";

    if (timeline.length === 0) {
      html += '<p class="timeline-note">Belum ada riwayat status.</p>';
    } else {
      html += '<div class="timeline-list">';
      timeline.forEach(function (step) {
        html += timelineRowState(step);
      });
      html += "</div>";
    }

    tl.innerHTML = html;
  }

  function renderStatus(data) {
    const orderId = data.order_id || "-";
    const recipient = data.recipient || {};
    const delivery = data.delivery || {};

    const idEl = document.getElementById("statusOrderId");
    if (idEl) idEl.textContent = orderId;

    const chatEl = document.getElementById("btnChatOwner");
    if (chatEl && chatEl.dataset.wa) {
      const msg =
        "Halo ACICU, saya mau konfirmasi pesanan " + orderId +
        " atas nama " + (recipient.nama || "-") + ".";
      chatEl.href = "https://wa.me/" + chatEl.dataset.wa + "?text=" + encodeURIComponent(msg);
    }

    const itemsEl = document.getElementById("statusOrderItems");
    if (itemsEl) itemsEl.innerHTML = renderStatusItems(data.items);

    const totalEl = document.getElementById("statusTotal");
    if (totalEl) totalEl.textContent = formatRupiah(data.total);

    const recipEl = document.getElementById("statusRecipient");
    if (recipEl) {
      const deliveryParts = [];
      if (delivery.tanggal) deliveryParts.push(formatTanggalIndo(delivery.tanggal));
      if (delivery.slot) deliveryParts.push("Slot " + delivery.slot + " WIB");

      let html =
        "<p><strong>" + escapeHtml(recipient.nama || "-") + "</strong></p>" +
        "<p>" + escapeHtml(recipient.whatsapp || "-") + "</p>" +
        "<p>" + escapeHtml(recipient.alamat || "-") + "</p>";

      if (deliveryParts.length) {
        html +=
          "<p><i class='fa-solid fa-calendar'></i> " +
          escapeHtml(deliveryParts.join(" · ")) +
          "</p>";
      }

      if (recipient.catatan) {
        html += "<p class='note'>Catatan: " + escapeHtml(recipient.catatan) + "</p>";
      }

      recipEl.innerHTML = html;
    }

    const badgeEl = document.getElementById("statusBadgeContainer");
    if (badgeEl) {
      const fulfillment = FULFILLMENT_META[data.fulfillment] || FULFILLMENT_META.baru;
      const payment = PAYMENT_META[data.paymentStatus] || PAYMENT_META.menunggu;
      badgeEl.innerHTML = statusBadge(fulfillment) + statusBadge(payment);
    }

    renderStatusTimeline(data);
  }

  function renderStatusLoading() {
    const tl = document.getElementById("statusTimeline");
    if (tl) {
      tl.innerHTML =
        '<h3><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Pesanan</h3>' +
        '<div class="status-empty">' +
        '<i class="fa-solid fa-spinner fa-spin"></i>' +
        "<strong>Memuat status pesanan...</strong>" +
        "<span>Mengambil data terbaru dari server.</span>" +
        "</div>";
    }
  }

  function renderStatusEmpty() {
    const idEl = document.getElementById("statusOrderId");
    if (idEl) idEl.textContent = "-";

    const badgeEl = document.getElementById("statusBadgeContainer");
    if (badgeEl) badgeEl.innerHTML = "";

    const tl = document.getElementById("statusTimeline");
    if (tl) {
      tl.innerHTML =
        '<h3><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Pesanan</h3>' +
        '<div class="status-empty">' +
        '<i class="fa-regular fa-clipboard"></i>' +
        "<strong>Belum ada pesanan untuk ditampilkan</strong>" +
        "<span>Pesanan yang baru dibuat akan muncul di halaman ini.</span>" +
        '<a href="/acicu">Mulai dari menu</a>' +
        "</div>";
    }
  }

  function renderStatusError(orderId, error) {
    const idEl = document.getElementById("statusOrderId");
    if (idEl) idEl.textContent = orderId || "-";

    const badgeEl = document.getElementById("statusBadgeContainer");
    if (badgeEl) badgeEl.innerHTML = "";

    let title = "Status pesanan gagal dimuat";
    let message = "Periksa koneksi internet lalu muat ulang halaman ini.";

    if (error && error.status === 404) {
      title = "Pesanan tidak ditemukan";
      message =
        "Pastikan halaman ini dibuka dari perangkat yang sama setelah melakukan pemesanan.";
    } else if (error && error.status === 503) {
      title = "Layanan status pesanan belum tersedia";
      message = "Silakan coba lagi beberapa saat lagi.";
    }

    const tl = document.getElementById("statusTimeline");
    if (tl) {
      tl.innerHTML =
        '<h3><i class="fa-solid fa-clock-rotate-left"></i> Riwayat Pesanan</h3>' +
        '<div class="status-empty">' +
        '<i class="fa-solid fa-triangle-exclamation"></i>' +
        "<strong>" + escapeHtml(title) + "</strong>" +
        "<span>" + escapeHtml(message) + "</span>" +
        "</div>";
    }
  }

  function initStatus() {
    const cfg = window.ACICU_CONFIG || {};
    const params = new URLSearchParams(window.location.search);
    const queryId = (params.get("order") || params.get("code") || "").trim();
    const saved = Order.current();
    const orderId = queryId || (saved && saved.id ? String(saved.id) : "");
    const savedPhone =
      saved &&
      saved.id &&
      String(saved.id) === orderId &&
      saved.recipient &&
      saved.recipient.whatsapp
        ? String(saved.recipient.whatsapp)
        : "";

    const btnNew = document.getElementById("btnNewOrder");
    if (btnNew) {
      btnNew.addEventListener("click", function () {
        Order.clear();
        Cart.clear();
        window.location.href = "/acicu";
      });
    }

    if (!orderId) {
      renderStatusEmpty();
      return;
    }

    if (!queryId && window.history && typeof window.history.replaceState === "function") {
      const shareUrl = new URL(window.location.href);
      shareUrl.searchParams.set("order", orderId);
      window.history.replaceState({}, "", shareUrl.toString());
    }

    const idEl = document.getElementById("statusOrderId");
    if (idEl) idEl.textContent = orderId;
    renderStatusLoading();

    const statusUrl =
      cfg.endpoints && cfg.endpoints.status
        ? cfg.endpoints.status.replace("__ORDER_ID__", encodeURIComponent(orderId))
        : "/acicu/status/" + encodeURIComponent(orderId);
    const streamUrl =
      cfg.endpoints && cfg.endpoints.orderStream
        ? cfg.endpoints.orderStream.replace("__ORDER_ID__", encodeURIComponent(orderId))
        : "/api/orders/" + encodeURIComponent(orderId) + "/stream";

    let hasRendered = false;
    let lastStatusKey = "";

    function statusKey(data) {
      return String((data && data.fulfillment) || "") + "|" + String((data && data.paymentStatus) || "");
    }

    function applyPayload(data, opts) {
      const next = data || {};
      const nextKey = statusKey(next);
      const changed = hasRendered && lastStatusKey && nextKey !== lastStatusKey;
      renderStatus(next);
      hasRendered = true;
      lastStatusKey = nextKey;
      if (changed && opts && opts.notify) {
        const meta = FULFILLMENT_META[next.fulfillment] || FULFILLMENT_META.baru;
        showStatusToast("Status pesanan diperbarui: " + meta.label);
      }
    }

    function load(isInitial) {
      if (!isInitial && document.hidden) return;

      const headers = { Accept: "application/json" };
      if (savedPhone) headers["X-Order-Phone"] = savedPhone;

      fetch(statusUrl, { headers: headers, cache: "no-store" })
        .then(function (response) {
          return response.json().catch(function () { return {}; }).then(function (data) {
            return { response: response, data: data };
          });
        })
        .then(function (result) {
          if (!result.response.ok) {
            const error = new Error((result.data && result.data.message) || "Gagal memuat status pesanan.");
            error.status = result.response.status;
            throw error;
          }
          applyPayload(result.data || {}, { notify: !isInitial });
        })
        .catch(function (error) {
          if (!hasRendered) renderStatusError(orderId, error);
        });
    }

    load(true);

    // Realtime utama: SSE (server kirim event saat status berubah).
    let es = null;
    const rtIndicator = document.getElementById("realtimeStatusIndicator");
    function setRt(text) { if (rtIndicator) rtIndicator.textContent = text; }
    function startStream() {
      if (es || typeof window.EventSource === "undefined") return;
      const url = new URL(streamUrl, window.location.origin);
      if (savedPhone) url.searchParams.set("phone", savedPhone);
      es = new EventSource(url.toString());
      es.onopen = function () { setRt("• realtime aktif"); };
      es.addEventListener("status", function (evt) {
        try {
          applyPayload(JSON.parse(evt.data || "{}"), { notify: true });
          setRt("• realtime aktif");
        } catch (e) { /* abaikan payload rusak */ }
      });
      es.onerror = function () {
        setRt("• menyambung ulang...");
        // EventSource reconnect otomatis; fetch fallback juga tetap jalan.
      };
    }
    startStream();

    // Fallback sinkronisasi berkala (juga menutup celah saat SSE reconnect).
    const timer = window.setInterval(function () { load(false); }, 15000);

    document.addEventListener("visibilitychange", function () {
      if (!document.hidden) load(false);
    });

    window.addEventListener("pagehide", function () {
      window.clearInterval(timer);
      if (es) { try { es.close(); } catch (e) {} es = null; }
    }, { once: true });
  }

  function renderItemsHtml(items) {
    if (!items || !items.length) return "";
    let html = "";
    items.forEach(function (i) {
      html +=
        '<div class="summary-item">' +
        '<img src="' + i.image + '" alt="' + i.name + '" />' +
        '<div class="summary-item-info">' +
        "<h4>" + i.name + "</h4>" +
        (i.variant ? '<span class="summary-item-variant">' + i.variant + "</span>" : "") +
        '<span class="summary-item-qty">' + i.qty + " x " + formatRupiah(i.price) + "</span>" +
        "</div>" +
        '<span class="summary-item-line">' + formatRupiah(i.price * i.qty) + "</span>" +
        "</div>";
    });
    return html;
  }

  function formatTanggalIndo(isoDate) {
    if (!isoDate) return "-";
    const parts = isoDate.split("-");
    if (parts.length !== 3) return isoDate;
    const d = new Date(parts[0], parts[1] - 1, parts[2]);
    return new Intl.DateTimeFormat("id-ID", {
      weekday: "long",
      day: "numeric",
      month: "long",
      year: "numeric",
    }).format(d);
  }

  /* ---------- Public API ---------- */
  window.AcicuCheckout = {
    Cart: Cart,
    Order: Order,
    formatRupiah: formatRupiah,
    formatWIB: formatWIB,
    initCart: initCartUI,
    initPreorder: initPreorder,
    initPayment: initPayment,
    initStatus: initStatus,
  };
})();
