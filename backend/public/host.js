import {actionRow, api, button, byId, element, emptyRow, failPage, link, notice, shell, submitWith} from "./common.js";
import {controls,rows,taskButton,money} from "./ui.js";

async function start() {
  await shell("host");
  const modal = byId("seat-modal"), select = byId("seat-table"), form = byId("form-seat");
  const feedback = element("div"), modalFeedback = element("div");
  const body = byId("host-res-tbody");
  const list = byId("tab-res");
  const filter = element("form", undefined, "row");
  const lookup = element("input");
  lookup.type = "search";
  lookup.placeholder = "Reservation number";
  lookup.setAttribute("aria-label", "Reservation number");
  const find = element("button", "Find reservation", "btn btn-sm btn-secondary");
  find.type = "submit";
  const refreshButton = button("Refresh", () => refresh().catch(failPage));
  const clear = button("Show arrivals", () => { lookup.value = queryId = ""; page = 1; refresh().catch(failPage); });
  filter.append(lookup, find, clear, refreshButton);
  list.prepend(filter);list.parentElement.prepend(feedback);
  const pages = element("div", undefined, "row");
  const previous = button("Previous", () => changePage(-1)), next = button("Next", () => changePage(1));
  pages.append(previous, next);
  list.append(pages);
  form.prepend(modalFeedback);
  modal.setAttribute("role", "dialog");
  modal.setAttribute("aria-labelledby", "seat-modal-title");
  modal.setAttribute("aria-modal", "true");
  byId("btn-walkin-modal").onclick=()=>openSeat({party_size:2,requestId:crypto.randomUUID()});
  for (const tab of document.querySelectorAll("[data-tab]")) tab.onclick=()=>{
    for(const other of document.querySelectorAll("[data-tab]")){other.classList.toggle("active",other===tab);byId("tab-"+other.dataset.tab).style.display=other===tab?"":"none";}
  };
  byId("host-floor-grid").closest(".card").querySelector(".card-sub").textContent = "Select a table to view its capacity and current visit.";
  byId("insp-sub").textContent = "Select a table on the floor plan.";
  byId("seat-guests").readOnly = true;
  let state, selectedTable, currentBooking, page = 1, queryId = "", request = 0;

  function available(t) {
    return t.maintenance_status === "Good" && ["Available","Reserved"].includes(t.table_status) && !t.session_id;
  }
  function changePage(delta) {
    page += delta;
    refresh().catch(failPage);
  }
  function showTable(t) {
    selectedTable = t.table_id;
    byId("insp-title").textContent = "Table " + t.table_number;
    byId("insp-sub").textContent = t.capacity + " seats · " + t.maintenance_status;
    const detail = element("p", t.table_status);
    byId("insp-body").replaceChildren(detail);
    if (t.session_id) {
      byId("insp-body").append(element("p", "Session #" + t.session_id + " · " + t.guest_count + " guests" +
        (t.reservation_id ? " · Reservation #" + t.reservation_id : "")));
      if(t.order_status!=="Paid")byId("insp-body").append(link("Open tableside menu", "qr-order.html?table=" + t.table_id + "&session=" + t.session_id, "btn btn-sm btn-secondary"));
      if(t.order_id)byId("insp-body").append(link("View table bill","cashier.html?mode=receipt&order="+t.order_id,"btn btn-sm btn-secondary"));
      byId("insp-body").append(taskButton("Confirm departure",()=>moveTable(t,"depart"),feedback));
    }
    if(!t.session_id&&["Dirty","Cleaning"].includes(t.table_status))byId("insp-body").append(taskButton("Mark table clean",()=>moveTable(t,"clean"),feedback));
    for (const tile of byId("host-floor-grid").children) tile.classList.toggle("selected", tile.dataset.id === String(t.table_id));
  }
  async function moveTable(t,action){const r=await api("tableAction",{table:t.table_id,visit:t.session_id??t.last_session_id??0,action});notice(feedback,"ok",t.table_number+" · "+r.status);await refresh();}
  async function updateArrival(source,id,status){await api("arrivalStatus",{source,id,status});notice(feedback,"ok","Arrival #"+id+" · "+status);await refresh();}
  function openSeat(row) {
    currentBooking = row;
    byId("seat-modal-title").textContent = row.reservation_id?"Seat reservation #"+row.reservation_id:row.waitlist_id?"Seat ticket #"+row.waitlist_id:"Seat a walk-in";
    byId("seat-modal-sub").textContent = row.contact_name||"Choose a table for the arriving party.";
    byId("seat-guests").value = row.party_size;
    byId("seat-guests").readOnly=!row.requestId;
    modalFeedback.replaceChildren();
    const choices=()=>{
    select.replaceChildren();
    for (const t of state.tables.filter(t => available(t) && t.capacity >= Number(byId("seat-guests").value))) {
      select.add(new Option(t.table_number + " (" + t.capacity + " seats)", t.table_id));
    }
    if (!select.length) select.add(new Option("No available table fits this party", ""));
    form.querySelector("[type=submit]").disabled = !select.value;
    };choices();byId("seat-guests").oninput=choices;
    modal.classList.add("open");
    select.focus();
  }
  function closeSeat() {
    modal.classList.remove("open");
    currentBooking = null;
  }
  byId("seat-close").onclick = closeSeat;
  modal.addEventListener("keydown", event => { if (event.key === "Escape") closeSeat(); });
  filter.onsubmit = event => {
    event.preventDefault();
    const id = lookup.value.trim().replace(/^#/, "");
    if (id && !/^[1-9]\d*$/.test(id)) return notice(feedback, "danger", "Enter a reservation number.");
    queryId = id;
    page = 1;
    feedback.replaceChildren();
    refresh().catch(failPage);
  };
  function render() {
    const tables = state.tables;
    byId("k-avail").textContent = tables.filter(available).length;
    byId("k-avail").nextElementSibling.textContent = tables.length + " tables in total";
    byId("k-occ").textContent = tables.filter(t => ["Seated","Ordered","Occupied"].includes(t.table_status)).length;
    byId("k-dirty").textContent = tables.filter(t => ["Paid","Dirty","Cleaning"].includes(t.table_status)).length;
    byId("k-queue").textContent = state.upcoming+" / "+state.wait.length;
    const grid = byId("host-floor-grid");
    grid.replaceChildren();
    for (const t of tables) {
      const style = t.maintenance_status === "Good" ? t.table_status.toUpperCase() : "BLOCKED";
      const tile = button("", () => showTable(t), "table-tile st-" + style);
      tile.dataset.id = t.table_id;
      tile.append(element("div", t.table_number + " · " + t.capacity + " seats", "table-tile-num"),
        element("div", t.maintenance_status === "Good" ? t.table_status : t.maintenance_status, "table-tile-sub"));
      grid.append(tile);
    }
    const active = tables.find(t => t.table_id === selectedTable);
    if (active) showTable(active);
    body.replaceChildren();
    for (const r of state.reservations) {
      const row = body.insertRow();
      row.dataset.reservation = r.reservation_id;
      const action = r.status === "Confirmed" ? controls(button("Seat guests", () => openSeat(r), "btn btn-sm btn-primary"),
        ...["Cancelled","No-show"].map(s=>taskButton(s==="Cancelled"?"Cancel":s,()=>updateArrival("reservation",r.reservation_id,s),feedback))) :
        element("span", r.table_number ? "Seated " + r.table_number : "—");
      actionRow(row, ["#" + r.reservation_id, r.contact_name, r.reserved_for, String(r.party_size), r.status], action);
      if (r.contact_phone) row.cells[1].append(element("div", r.contact_phone, "form-hint"));
    }
    if (!body.rows.length) emptyRow(body, queryId ? "No matching reservation." : "No arriving reservations.");
    rows("host-wl-tbody",state.wait.map(w=>["#"+w.waitlist_id,w.contact_name,w.party_size,w.joined_at,w.status,
      controls(button("Seat guests",()=>openSeat(w)),...["Called","Cancelled","No-show"].filter(s=>s!==w.status).map(s=>taskButton(s==="Called"?"Call party":s,()=>updateArrival("wait",w.waitlist_id,s),feedback)))]));
    rows("host-pay-tbody",state.payments.map(p=>["#"+p.payment_id,link("#"+p.order_id,"cashier.html?mode=receipt&order="+p.order_id),
      p.table_number,p.method,money(p.amount),money(p.tip_amount),money(Number(p.amount)+Number(p.tip_amount)),p.paid_at]));
    previous.disabled = page === 1;
    next.disabled = !state.more;
    pages.style.display = page > 1 || state.more ? "" : "none";
  }
  async function refresh() {
    const version = ++request;
    const result = await api("host", undefined, {id: queryId, page});
    if (version !== request) return;
    state = result;
    render();
  }
  submitWith(form, modalFeedback, async () => {
    const id = currentBooking.reservation_id;
    const table = Number(select.value);
    const result = id?await api("seat", {id, table}):await api("seatOther",{table,wait:currentBooking.waitlist_id,party:Number(byId("seat-guests").value),requestId:currentBooking.requestId});
    closeSeat();
    if(id)queryId = lookup.value = String(id);
    selectedTable = table;
    page = 1;
    notice(feedback, "ok", (id?"Reservation #"+id:"Party")+" seated at " + result.table + ". Session #" + result.session + ".");
    await refresh().catch(failPage);
  });
  await refresh();
  document.querySelector(".app-shell").hidden = false;
  window.setInterval(() => { if (!document.hidden && !currentBooking) refresh().catch(error => notice(feedback, "danger", error.message)); }, 10000);
  window.addEventListener("pageshow", event => { if (event.persisted) location.reload(); });
}
start().catch(failPage);
