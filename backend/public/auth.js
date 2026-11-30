import {api, byId, failPage, notice, shell, submitWith} from "./common.js";

async function start() {
  await shell("auth");
  const login = byId("login-alert");
  const registered = byId("reg-alert");
  const guest = byId("form-cust-login");
  const staff = byId("form-staff-login");
  const registration = byId("form-register");
  function tab(isStaff) {
    guest.style.display = isStaff ? "none" : "";
    staff.style.display = isStaff ? "" : "none";
    byId("tab-login-staff").classList.toggle("active", isStaff);
    byId("tab-login-cust").classList.toggle("active", !isStaff);
    login.replaceChildren();
  }
  byId("tab-login-cust").onclick = () => tab(false);
  byId("tab-login-staff").onclick = () => tab(true);
  const params = new URLSearchParams(location.search);
  if (params.get("role") === "staff") {
    tab(true);
    notice(login, "info", "Sign in with your staff account to open your workspace.");
  } else if (params.get("next") === "reservations") {
    notice(login, "info", "Sign in or create a guest account to book a table.");
  }

  submitWith(guest, login, async () => {
    await api("guestLogin", {phone: byId("cust-phone").value, password: byId("cust-pass").value});
    location.replace(params.get("next")==="reservations" ? "reservations.html" : "customer-center.html");
  });
  submitWith(staff, login, async () => {
    const result = await api("staffLogin", {employee: byId("staff-code").value, password: byId("staff-pass").value,
      workspace: ["host","kitchen","server","checkout","staff","manager"].includes(params.get("next")) ? params.get("next") : undefined});
    const pages={host:"host",server:"server",kitchen:"kitchen",checkout:"cashier",staff:"staff-profile",manager:"manager-dashboard"};
    let destination=pages[result.workspace]+".html";
    const requested=params.get("view");
    if(result.workspace==="manager" && ["manager-ops","manager-tips"].includes(requested)){
      destination=requested+".html"+(requested==="manager-tips"&&/^\d+$/.test(params.get("id")||"")?"?id="+params.get("id"):"");
    }else if(requested==="cashier"){
      const receipt=new URLSearchParams();
      if(params.get("mode")==="receipt")receipt.set("mode","receipt");
      if(/^\d+$/.test(params.get("order")||""))receipt.set("order",params.get("order"));
      destination="cashier.html"+(receipt.size?"?"+receipt:"");
    }
    location.replace(destination);
  });
  submitWith(registration, registered, async () => {
    const phone = byId("reg-phone").value;
    const password = byId("reg-pass").value;
    if (password !== byId("reg-pass2").value) throw new Error("Your passwords do not match. Please try again.");
    const result = await api("register", {
      name: byId("reg-name").value, phone, email: byId("reg-email").value, password,
      joinRewards: byId("reg-join-loyalty").checked, autoLogin: byId("reg-auto-login").checked
    });
    if (result.signedIn) return location.replace(params.get("next")==="reservations" ? "reservations.html" : "customer-center.html");
    registration.reset();
    tab(false);
    byId("cust-phone").value = phone;
    notice(registered, "ok", "Account created. Sign in with your phone number and password.");
    byId("cust-pass").focus();
  });
}
start().catch(failPage);
