import {api, button, byId, element, failPage, notice, shell,submitWith} from "./common.js";
import {dishThumb,rows,taskButton} from "./ui.js";

const steps = [
  {status: "QUEUED", label: "Queued", action: "Start prep", next: "PREPARING"},
  {status: "PREPARING", label: "Preparing", action: "Mark ready", next: "READY"},
  {status: "READY", label: "Ready to serve"},
  {status: "SERVED", label: "Served"}
];

async function start() {
  await shell("kitchen");
  const tabs = byId("kds-station-tabs"), board = byId("kds-kanban"), orders = byId("kds-order-view");
  const toggle = byId("btn-toggle-view"), served = byId("chk-show-served");
  const feedback = element("div");
  tabs.before(feedback);
  let data, station = 0, grouped = false, reading = 0;
  let dishes = new Map(), menuSnapshot = "", catalog, catalogScope, catalogRead = 0;
  const pending = new Set();
  async function advance(item, target) {
    if (pending.has(item.order_item_id)) return;
    pending.add(item.order_item_id);
    render();
    try {
      await api("advanceTicket", {id: item.order_item_id, target});
      notice(feedback, "ok", item.table_number + " · " + item.item_name + (target === "READY" ? " is ready to serve." : " is being prepared."));
    } catch (error) {
      notice(feedback, "danger", error.message);
    } finally {
      pending.delete(item.order_item_id);
      await refresh(true);
    }
  }
  function ticket(item) {
    const step = steps.find(step => step.status === item.item_status);
    const card = element("div", undefined, "kds-ticket st-" + item.item_status);
    card.dataset.item = item.order_item_id;
    card.dataset.status = item.item_status;
    const dish = element("div", undefined, "kds-ticket-dish"), info = element("div", undefined, "dish-text");
    const menuDish = dishes.get(Number(item.menu_item_id));
    const thumb = dishThumb(item.menu_item_id, item.item_name, menuDish?.has_image, menuDish?.image_version);
    if (thumb) dish.append(thumb);
    info.append(element("div", item.item_name, "kds-dish-name"),
      element("div", item.station_name + " · Round #" + item.sub_order_id +
        (item.channel === "QR_Code" ? " · Tableside QR" : " · Server POS"), "form-hint"));
    dish.append(info);
    card.append(element("strong", item.table_number + " · Order #" + item.order_id), dish);
    if (item.notes) card.append(element("div", "Notes: " + item.notes));
    if (grouped) card.append(element("span", step.label, "badge badge-neutral"));
    if (step.next) {
      const action = button(step.action, () => advance(item, step.next), "btn btn-sm " + (step.next === "READY" ? "btn-ok" : "btn-primary"));
      action.disabled = pending.has(item.order_item_id);
      card.append(action);
    } else if (item.item_status === "READY") card.append(element("div", "Awaiting table service", "form-hint"));
    return card;
  }
  function render() {
    if (!data) return;
    tabs.replaceChildren();
    const choose = (id, name) => tabs.append(button(name, () => {
      station = id; render();
    }, "tab-btn" + (id === station ? " active" : "")));
    if (data.stations.length > 1) choose(0, "All assigned stations");
    for (const s of data.stations) choose(Number(s.station_id), s.station_name + (s.station_status === "Inactive" ? " · Inactive" : ""));
    if (data.stations.some(s=>s.station_status==="Inactive" && (!station || Number(s.station_id)===station)))
      tabs.append(element("p","An assigned station is paused. Coordinate its outstanding tickets with the shift supervisor.","form-hint"));
    if (!data.stations.length) tabs.append(element("p", "No prep stations are assigned to this account."));
    const visible = data.tickets.filter(t => (!station || Number(t.station_id) === station) && (served.checked || t.item_status !== "SERVED"));
    orders.replaceChildren();
    board.replaceChildren();
    orders.style.display = grouped ? "" : "none";
    board.style.display = grouped ? "none" : "";
    toggle.textContent = grouped ? "View by item" : "View by order";
    if (grouped) {
      const groups = new Map();
      for (const item of visible) {
        if (!groups.has(item.order_id)) {
          const group = element("section", undefined, "card stack");
          group.append(element("strong", item.table_number + " · Order #" + item.order_id));
          groups.set(item.order_id, group);
          orders.append(group);
        }
        groups.get(item.order_id).append(ticket(item));
      }
      if (!groups.size) orders.append(element("p", "No matching tickets.", "form-hint"));
      return;
    }
    for (const step of steps.filter(step => step.status !== "SERVED" || served.checked)) {
      const column = element("div", undefined, "kds-col");
      const head = element("div", undefined, "kds-col-head");
      const matches = visible.filter(t => t.item_status === step.status);
      head.append(element("strong", step.label), element("span", matches.length, "badge badge-burgundy"));
      column.append(head, ...matches.map(ticket));
      if (!matches.length) column.append(element("p", "No items in this column.", "form-hint"));
      board.append(column);
    }
  }
  async function refresh(force = false) {
    const version = ++reading;
    try {
      const [result, menu] = await Promise.all([api("kitchen"), api("menu")]);
      if (version !== reading) return;
      const assigned = new Set(result.stations.map(s => Number(s.station_id)));
      const items = menu.items.filter(m => assigned.has(Number(m.station_id)));
      const snapshot = JSON.stringify(items);
      const menuChanged = snapshot !== menuSnapshot;
      if (menuChanged) {
        dishes = new Map(items.map(m => [Number(m.menu_item_id),m]));
        menuSnapshot = snapshot;
        if (catalog) drawCatalog();
      }
      if (force || menuChanged || JSON.stringify(result) !== JSON.stringify(data)) {
        data = result;
        if (data.stations.length === 1) station = Number(data.stations[0].station_id);
        render();
      }
      // Sales totals only need loading when the set of dishes for this cook changes.
      const scope = JSON.stringify(items.map(m => [m.menu_item_id,m.station_id]));
      if (scope !== catalogScope) await loadCatalog(scope);
    } catch (error) {
      if (version === reading) notice(feedback, "danger", error.message);
    }
  }
  toggle.onclick = () => { grouped = !grouped; render(); };
  served.onchange = render;
  toggle.before(button("Refresh", () => refresh()));
  const sort=byId("kds-dish-sort"),reqForm=byId("form-dish-req");
  function drawCatalog(){
    if (!catalog) return;
    const list=catalog.dishes.filter(m=>dishes.has(Number(m.menu_item_id)))
      .map(m=>({...m,...dishes.get(Number(m.menu_item_id))}))
      .sort((a,b)=>sort.value==="name"?a.item_name.localeCompare(b.item_name):sort.value==="price"?b.current_price-a.current_price:b.sold-a.sold);
    rows("kds-dishes-tbody",list.map(m=>{
      const cell=element("div",undefined,"dish-cell"),thumb=dishThumb(m.menu_item_id,m.item_name,m.has_image,m.image_version);
      if(thumb)cell.append(thumb);cell.append(element("strong",m.item_name));
      return [m.menu_item_id,cell,m.station_name,m.sold,m.availability,
        taskButton(m.availability==="Available"?"Request suspension":"Request reinstatement",async()=>{
          const target=m.availability==="Available"?"Suspended":"Available";
          await api("request",{kind:"Availability",item:m.menu_item_id,target,subject:m.item_name,detail:"Requested status: "+target});await loadCatalog();
        },feedback)];
    }));
    byId("dr-list").replaceChildren(...catalog.requests.map(r=>element("p",r.subject+" · "+r.kind+" · "+r.status)));
  }
  async function loadCatalog(scope=catalogScope){
    const version=++catalogRead, result=await api("requests");
    if(version!==catalogRead)return;
    catalog=result;catalogScope=scope;drawCatalog();
  }
  submitWith(reqForm,feedback,async()=>{await api("request",{kind:byId("dr-type").value,subject:byId("dr-name").value,detail:byId("dr-ing").value});reqForm.reset();await loadCatalog();});
  sort.onchange=drawCatalog;
  await refresh();
  document.querySelector(".app-shell").hidden = false;
  let polling = false;
  const poll = async () => {
    if (document.hidden || pending.size || polling) return;
    polling = true;
    try { await refresh(); } finally { polling = false; }
  };
  window.addEventListener("focus", poll);
  window.setInterval(poll, 4000);
}
start().catch(failPage);
