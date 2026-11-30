export const byId = id => document.getElementById(id);
const preview = "https://jadexinyue.github.io/DBMS-2026FALLGP13/";
let csrf;
let lastSql;

export function element(tag, text, className) {
  const node = document.createElement(tag);
  if (text !== undefined) node.textContent = text;
  if (className) node.className = className;
  return node;
}

export function notice(container, type, message) {
  const box = element("div", message, "callout callout-" + type);
  box.setAttribute("role", type === "danger" ? "alert" : "status");
  container.replaceChildren(box);
}

export function button(label, action, classes = "btn btn-sm btn-secondary") {
  const btn = element("button", label, classes);
  btn.type = "button";
  btn.addEventListener("click", action);
  return btn;
}

export function actionRow(row, values, action) {
  for (const value of values) row.append(element("td", value));
  const cell = element("td");
  cell.append(action);
  row.append(cell);
}

export function emptyRow(body, message) {
  const row = body.insertRow();
  const cell = row.insertCell();
  cell.colSpan = 6;
  cell.textContent = message;
}

export async function api(action, data, params = {}) {
  const url = new URL("api.php", location.href);
  url.search = new URLSearchParams({action, ...params});
  const options = {cache: "no-store", credentials: "same-origin"};
  if (data !== undefined) {
    options.method = "POST";
    options.headers = {"Content-Type": "application/json", "X-CSRF-Token": csrf};
    options.body = JSON.stringify(data);
  }
  let response;
  let result;
  try {
    response = await fetch(url, options);
    result = await response.json();
    const timing=response.headers.get("Server-Timing")?.match(/db;dur=([\d.]+)/);
    if (timing) {
      lastSql=Number(timing[1]);
      const output=byId("sd-query-time");
      if (output) output.textContent="Query time " + lastSql.toFixed(2) + " ms";
    }
  } catch {
    throw new Error("Could not reach SmartDine. Check the connection and try again.");
  }
  if (!response.ok) {
    const login=document.querySelector('meta[name="smartdine-login"]')?.content;
    if(login && (response.status===401 || response.headers.get("X-SmartDine-Reauthenticate")==="1"))location.replace(login);
    const error = new Error(result.error || "The request could not be completed.");
    error.status = response.status;
    throw error;
  }
  return result;
}

export function link(text, url, cls) {
  const a = element("a", text, cls);
  a.href = url;
  return a;
}

export async function shell(page) {
  const session = await api("session");
  csrf = session.csrf;
  const user = session.user;
  const brand = link("", "./", "brand-lockup");
  brand.append(element("span", "S", "brand-mark"), element("span", "SmartDine", "brand-title"));
  const nav = element("nav", undefined, "public-nav");
  const publicLinks=[["Home","index"],["Reservations","reservations"],["Waitlist","waitlist"],["Order at table","qr-order"],["My dining","customer-center"],["Sign in","auth"]];
  for (const [label,path] of publicLinks) if (path!=="auth" || !user) nav.append(link(label,path+".html",page===path?"active":""));
  const staffLinks=[["Host station","host","host"],["Server POS","server","server"],["Kitchen","kitchen","kitchen"],
    ["Checkout","cashier","checkout"],["My work","staff-profile","staff"],["Manager overview","manager-dashboard","manager"],
    ["Operations","manager-ops","manager"],["Tip allocation","manager-tips","manager"]];
  const allowed=staffLinks.filter(([,path,role])=>(user?.workspaces||[]).includes(role));
  const account = element("div", undefined, "account-actions");
  if (user) {
    const logout = button("Sign out", async () => {
      try {
        await api("logout", {});
        location.replace("auth.html");
      } catch (error) {
        notice(account, "danger", error.message);
      }
    }, "btn btn-sm btn-secondary");
    logout.id = "sd-signout";
    account.append(element("span", user.name, "badge badge-gold"), logout);
  }
  const sidebar = byId("sd-sidebar");
  if (sidebar) {
    const section = element("div", undefined, "sidebar-brand");
    section.append(brand);
    const menu = button("Workspace menu", () => {
      menu.setAttribute("aria-expanded", String(sidebar.classList.toggle("show-nav")));
    }, "staff-nav-toggle");
    menu.setAttribute("aria-expanded", "false");
    const list=element("ul",undefined,"sidebar-nav");
    for (const [label,path] of [...allowed,["Restaurant home","index"]]) {
      const item=element("li"); item.append(link(label,path+".html",page===path?"active":"")); list.append(item);
    }
    sidebar.append(section, menu, element("div","Staff workspace","sidebar-section-title"),account,list);
  } else {
    const header = element("header", undefined, "public-header");
    const inner = element("div", undefined, "public-header-inner");
    if (allowed.length) nav.append(link("My workspace",allowed[0][1]+".html"));
    inner.append(brand, nav, account);
    header.append(inner);
    byId("sd-header").append(header);
  }
  const footer = element("footer", undefined, "site-footer");
  const timing=element("span",lastSql===undefined?"":"Query time "+lastSql.toFixed(2)+" ms"); timing.id="sd-query-time";
  footer.append(element("strong", "SmartDine"), timing, link("Static site preview", preview));
  byId("sd-footer").append(footer);
  return session;
}

export function submitWith(form, feedback, work) {
  const submit = form.querySelector('[type="submit"]');
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (submit.disabled) return;
    submit.disabled = true;
    try {
      await work();
    } catch (error) {
      notice(feedback, "danger", error.message);
    } finally {
      submit.disabled = false;
    }
  });
  if(submit.hasAttribute("data-await-handler")){
    submit.removeAttribute("data-await-handler");
    submit.disabled=false;
  }
}

export function failPage(error) {
  const target = document.querySelector("main") || document.body;
  const feedback = element("div");
  target.prepend(feedback);
  const hidden = document.querySelector(".app-shell[hidden]");
  if (hidden) hidden.hidden = false;
  notice(feedback, "danger", error.message);
}
