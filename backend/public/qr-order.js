import {api, button, byId, element, failPage, notice, shell, submitWith} from "./common.js";

const money = value => "$" + Number(value).toFixed(2);
const states = {QUEUED: "Queued", PREPARING: "Preparing", READY: "Ready to serve", SERVED: "Served", CANCELLED: "Cancelled"};

async function start() {
  byId("btn-submit-qr").disabled = true;
  byId("qr-checkout").hidden = true;
  const [, catalog] = await Promise.all([shell("qr-order"), api("menu")]);
  const dishes = new Map(catalog.items.map(dish => [Number(dish.menu_item_id), dish]));
  const categories = new Map(catalog.categories.map(c => [Number(c.category_id), c.category_name]));
  const entry = byId("qr-modal"), done = byId("done-modal"), guard = byId("qr-guard-alert");
  const search = byId("qr-search"), note = byId("cart-note"), place = byId("btn-submit-qr");
  const shortcut = byId("cart-shortcut"), rounds = byId("table-rounds-box");
  for (const [dialog, title] of [[entry, "Enter table number"], [done, "Order sent to the kitchen"]]) {
    dialog.setAttribute("role", "dialog");
    dialog.setAttribute("aria-modal", "true");
    dialog.setAttribute("aria-label", title);
  }
  note.maxLength = 500;
  rounds.tabIndex = -1;
  for (const track of document.querySelectorAll('a[href="customer-center.html"]')) {
    track.href = "#table-rounds-box";
    track.onclick = () => { done.classList.remove("open"); rounds.focus(); };
  }
  new IntersectionObserver(([panel]) => shortcut.classList.toggle("cart-in-view", panel.isIntersecting))
    .observe(byId("round-cart"));

  let binding = null, order = null, category = 0, readVersion = 0, placing = false;
  let cart = new Map(), requestId = null;
  function canOrder() { return Boolean(order && !order.orderingNotice && !placing); }
  function draftKey() { return "smartdine.qr.cart." + binding.visit; }
  function saveDraft() {
    if (!binding) return;
    if (!cart.size && !note.value) sessionStorage.removeItem(draftKey());
    else sessionStorage.setItem(draftKey(), JSON.stringify({items: [...cart], note: note.value, requestId}));
  }
  function loadDraft() {
    let draft;
    try { draft = JSON.parse(sessionStorage.getItem(draftKey())); } catch { /* Use an empty cart. */ }
    cart = new Map((draft?.items || []).filter(([id, qty]) => dishes.has(id) && Number.isInteger(qty) && qty >= 1 && qty <= 99));
    note.value = draft?.note || "";
    requestId = draft?.requestId || null;
  }
  function changeQuantity(id, delta) {
    if (!canOrder()) return;
    const qty = (cart.get(id) || 0) + delta;
    if (qty > 99) return notice(guard, "warn", "You can add up to 99 portions of each dish.");
    if (qty > 0) cart.set(id, qty);
    else cart.delete(id);
    requestId = null;
    saveDraft();
    renderMenu();
    renderCart();
  }
  note.oninput = () => { requestId = null; saveDraft(); };

  function renderMenu() {
    const grid = byId("qr-menu-grid");
    grid.replaceChildren();
    for (const [id, dish] of dishes) {
      if (category && category !== Number(dish.category_id)) continue;
      if (!dish.item_name.toLowerCase().includes(search.value.trim().toLowerCase())) continue;
      const available = dish.availability === "Available";
      const card = element("article", undefined, available ? "dish-card" : "dish-card soldout");
      const picture = element("div", undefined, "dish-img-wrap");
      const img = element("img");
      img.alt = dish.item_name;
      img.loading = "lazy";
      if(dish.has_image){
        img.src = "dish-image.php?id=" + id;
        img.onerror = () => picture.remove();
        picture.append(img);
      }
      const body = element("div", undefined, "dish-body");
      const foot = element("div", undefined, "dish-footer");
      foot.append(element("span", money(dish.current_price), "dish-price"));
      if (available) {
        const add = button(cart.has(id) ? "+ Add (" + cart.get(id) + ")" : "+ Add", () => changeQuantity(id, 1), "btn btn-sm btn-primary add-cart-btn");
        add.disabled = !canOrder();
        add.dataset.id = id;
        foot.append(add);
      } else foot.append(element("span", "Unavailable", "badge badge-danger"));
      body.append(element("div", categories.get(Number(dish.category_id)), "dish-cat"), element("div", dish.item_name, "dish-name"), foot);
      card.append(picture, body);
      grid.append(card);
    }
    if (!grid.children.length) grid.textContent = "No matching menu items.";
  }
  const tabs = byId("qr-cat-tabs");
  for (const [id, name] of [[0, "All"], ...categories]) {
    const tab = button(name, () => {
      category = id;
      for (const child of tabs.children) child.classList.toggle("active", child === tab);
      renderMenu();
    }, "tab-btn" + (id === 0 ? " active" : ""));
    tabs.append(tab);
  }
  search.oninput = renderMenu;
  function renderCart() {
    const list = byId("cart-items-list");
    list.replaceChildren();
    let count = 0, cents = 0;
    for (const [id, qty] of cart) {
      const dish = dishes.get(id);
      const row = element("div", undefined, "between");
      const labels = element("div");
      labels.append(element("strong", dish.item_name), element("div", money(dish.current_price) + " × " + qty, "form-hint"));
      const adjust = element("div", undefined, "row");
      for (const [delta, label] of [[-1, "−"], [1, "+"]]) {
        const btn = button(label, () => changeQuantity(id, delta));
        btn.setAttribute("aria-label", (delta === 1 ? "Add one " : "Remove one ") + dish.item_name);
        btn.disabled = !canOrder();
        adjust.append(btn);
      }
      row.append(labels, adjust);
      list.append(row);
      count += qty;
      cents += Math.round(Number(dish.current_price) * 100) * qty;
    }
    if (!count) list.append(element("div", "Your cart is empty. Choose a dish to start this round.", "form-hint"));
    const label = count + (count === 1 ? " item" : " items");
    byId("cart-count-badge").textContent = label;
    byId("cart-subtotal").textContent = money(cents / 100);
    shortcut.hidden = !count || !canOrder();
    shortcut.textContent = "View cart · " + label;
    place.disabled = !count || !canOrder();
    note.disabled = !canOrder();
    byId("btn-open-qr-modal").disabled = placing;
  }
  function renderOrder() {
    const table = order?.table;
    const checkout=byId("qr-checkout");
    checkout.hidden=!table?.order_id;
    if (table?.order_id) checkout.href="cashier.html?mode=self&order="+table.order_id;
    byId("qr-session-headline").textContent = table ? table.table_number + " · " + table.guest_count + " guests" : "Choose your table";
    byId("qr-session-sub").textContent = table ? "Visit #" + table.session_id + (table.order_id ? " · Order #" + table.order_id : " · Ready to order.") :
      "Once seated, enter your table number or scan its QR code.";
    rounds.replaceChildren();
    let lastRound = null, group;
    for (const item of order?.items || []) {
      if (lastRound !== item.sub_order_id) {
        lastRound = item.sub_order_id;
        group = element("div", undefined, "stack");
        group.append(element("strong", "Round #" + lastRound + (item.channel === "QR_Code" ? " · Guest QR" : " · Staff POS")));
        rounds.append(group);
      }
      const row = element("div", undefined, "between");
      row.dataset.item = item.order_item_id;
      row.dataset.status = item.item_status;
      row.append(element("span", item.item_name + (item.notes ? " (" + item.notes + ")" : "")),
        element("span", states[item.item_status], "badge badge-neutral"));
      group.append(row);
    }
    if (!rounds.children.length) rounds.append(element("div", "No items have been ordered yet.", "form-hint"));
    if (table?.order_id) rounds.append(element("strong", "Order #" + table.order_id + " total with tax · " + money(table.total_amount)));
  }
  async function refresh() {
    if (!binding) return;
    const version = ++readVersion;
    const allowed = canOrder();
    try {
      const result = await api("tableOrder", undefined, {visit: binding.visit});
      if (version !== readVersion) return;
      const changed = JSON.stringify(order) !== JSON.stringify(result);
      order = result;
      if (changed) {
        guard.replaceChildren();
        if (order.orderingNotice) notice(guard, "warn", order.orderingNotice);
        renderOrder();
      }
    } catch (error) {
      if (version !== readVersion) return;
      if (error.status === 403 || error.status === 409) {
        binding = order = null;
        cart.clear();
        note.value = "";
        requestId = null;
        renderOrder();
      }
      notice(guard, "danger", error.message);
    }
    if (allowed !== canOrder()) { renderMenu(); renderCart(); }
  }
  async function bind(payload) {
    const result = await api("bindTable", payload);
    ++readVersion;
    binding = result;
    order = null;
    loadDraft();
    const url = new URL(location.href);
    url.searchParams.delete("code");
    url.searchParams.set("table", result.table);
    url.searchParams.set("session", result.visit);
    history.replaceState(null, "", url);
    guard.replaceChildren();
    entry.classList.remove("open");
    renderMenu();
    renderCart();
    await refresh();
  }
  function openEntry() {
    byId("table-code-form").reset();
    byId("qr-modal-msg").replaceChildren();
    entry.classList.add("open");
    byId("table-code").focus();
  }
  byId("btn-open-qr-modal").onclick = openEntry;
  byId("btn-close-qr-modal").onclick = () => entry.classList.remove("open");
  byId("btn-close-done").onclick = () => done.classList.remove("open");
  document.addEventListener("keydown", event => {
    if (event.key === "Escape") { entry.classList.remove("open"); done.classList.remove("open"); }
  });
  submitWith(byId("table-code-form"), byId("qr-modal-msg"), () => bind({code: byId("table-code").value}));
  place.onclick = async () => {
    if (!canOrder() || !cart.size) return;
    placing = true;
    renderCart();
    renderMenu();
    try {
      requestId ??= crypto.randomUUID();
      saveDraft();
      const result = await api("placeRound", {visit: binding.visit, requestId, note: note.value,
        items: [...cart].map(([id, qty]) => ({id, qty}))});
      const tableNumber = order.table.table_number;
      cart.clear();
      note.value = "";
      requestId = null;
      saveDraft();
      guard.replaceChildren();
      byId("done-modal-detail").textContent = tableNumber + " · Order #" + result.order + " · Round #" + result.round;
      done.classList.add("open");
      byId("btn-close-done").focus();
      await refresh();
    } catch (error) {
      await refresh();
      notice(guard, "danger", error.message);
    } finally {
      placing = false;
      renderCart();
      renderMenu();
    }
  };

  const params = new URLSearchParams(location.search);
  const dish = dishes.get(Number(params.get("dish")));
  if (dish) search.value = dish.item_name;
  renderMenu(); renderCart(); renderOrder();
  if (params.has("table") || params.has("code")) {
    const payload = params.has("table") ? {table: params.get("table")} : {code: params.get("code")};
    if (params.has("session")) payload.session = params.get("session");
    try { await bind(payload); } catch (error) { notice(guard, "danger", error.message); }
  } else openEntry();
  const poll = () => { if (!document.hidden && !placing && !entry.classList.contains("open")) refresh().catch(failPage); };
  window.setInterval(poll, 4000);
  window.addEventListener("focus", poll);
}
start().catch(failPage);
