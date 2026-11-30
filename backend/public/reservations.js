import {actionRow, api, button, byId, element, emptyRow, failPage, notice, shell, submitWith} from "./common.js";

async function start() {
  const {user, now} = await shell("reservations");
  const name = byId("r-name"), phone = byId("r-phone"), day = byId("r-date"), time = byId("r-time");
  const search = byId("res-search"), status = byId("res-status"), feedback = byId("res-alert");
  const body = byId("res-tbody");
  const {slots}=await api("slots");
  const labels=new Map([...time.options].map(o=>[o.value,o.textContent]));
  time.replaceChildren(...slots.map(s=>new Option(labels.get(s.service_time)||s.service_time.slice(0,5),s.service_time)));
  name.value = user.name;
  phone.value = user.phone;
  for (const field of [name, phone, day, time, byId("r-party")]) field.required = true;
  day.min = day.value = now.slice(0, 10);
  const entered = Date.now();
  const clock = () => new Date(Date.parse(now.replace(" ", "T") + "Z") + Date.now() - entered)
    .toISOString().slice(0, 19).replace("T", " ");
  function setTimes() {
    for (const option of time.options) option.disabled = day.value + " " + option.value <= clock();
    const next = [...time.options].find(option => !option.disabled);
    time.value = next?.value || "";
    return Boolean(next);
  }
  if (!setTimes()) {
    day.valueAsNumber += 86400000;
    setTimes();
  }
  day.onchange = () => {
    feedback.replaceChildren();
    if (!setTimes()) notice(feedback, "warn", "No time slots remain for this date. Choose another day.");
  };
  let rows = [];
  function render() {
    const term = search.value.trim().replace(/^#/, "").toLowerCase();
    body.replaceChildren();
    for (const row of rows) {
      if (status.value !== "ALL" && status.value !== row.status) continue;
      if (!String(row.reservation_id).includes(term) && !row.contact_name.toLowerCase().includes(term)) continue;
      const id = row.reservation_id;
      const action = row.status === "Confirmed" ? button("Cancel reservation", async event => {
        event.currentTarget.disabled = true;
        try {
          await api("cancel", {id});
          notice(feedback, "ok", "Reservation #" + id + " cancelled.");
        } catch (error) {
          notice(feedback, "danger", error.message);
        }
        await refresh().catch(failPage);
      }, "btn btn-sm btn-danger") : element("span", row.table_number ? "Seated " + row.table_number : "—");
      actionRow(body.insertRow(), ["#" + id, row.contact_name, row.reserved_for, String(row.party_size), row.status], action);
    }
    if (!body.rows.length) emptyRow(body, "No matching reservations.");
  }
  async function refresh() {
    rows = (await api("reservations")).reservations;
    render();
  }
  search.oninput = status.onchange = render;
  for (const value of ["Pending", "No-show"]) status.add(new Option(value, value));
  submitWith(byId("form-reservation"), feedback, async () => {
    const payload = {name: name.value.trim(), phone: phone.value.trim(), slot: day.value + " " + time.value,
                     party: Number(byId("r-party").value)};
    // Reuse the key on a lost response. Only a pending form lives in this tab.
    const key = "smartdine.pendingBooking." + user.id;
    const signature = JSON.stringify(payload);
    const previous = JSON.parse(sessionStorage.getItem(key) || "null");
    const requestId = previous?.signature === signature ? previous.id : crypto.randomUUID();
    sessionStorage.setItem(key, JSON.stringify({signature, id: requestId}));
    const result = await api("reserve", {...payload, requestId});
    sessionStorage.removeItem(key);
    notice(feedback, "ok", "Reservation confirmed! Your number is #" + result.id + ". Give the host your reservation number or name when you arrive.");
    name.value = "";
    search.value = "";
    status.value = "ALL";
    await refresh().catch(() => {
      feedback.append(element("p", "Refresh the page to reload your reservation list."));
    });
  });
  await refresh();
  window.addEventListener("pageshow", event => { if (event.persisted) location.reload(); });
  window.addEventListener("focus", () => refresh().catch(failPage));
}
start().catch(failPage);
