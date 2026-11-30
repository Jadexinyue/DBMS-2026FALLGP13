import {shell,failPage,submitWith} from "./common.js";
import {api,byId,rows,taskButton,notice,refreshOnFocus} from "./ui.js";
async function start(){
  const {user}=await shell("waitlist"), box=byId("wl-alert"),filter=byId("wl-filter");let tickets=[],key=crypto.randomUUID();
  if(user?.role==="guest")byId("wl-name").value=user.name;
  function draw(){rows("wl-tbody",tickets.filter(w=>filter.value.toLowerCase()==="all"||w.status===filter.value).map(w=>[
    "#"+w.waitlist_id,w.contact_name,w.party_size,w.joined_at,w.status,["Waiting","Called"].includes(w.status)?taskButton("Leave queue",async()=>{
      await api("leaveWait",{id:w.waitlist_id});await load();
    },box):w.table_number||"—"]));}
  async function load(){const q=await api("waitlist");tickets=q.entries;byId("wl-waiting-cnt").textContent=q.waiting;byId("wl-avail-cnt").textContent=q.available;
    byId("wl-est-min").textContent=q.waiting?q.waiting*6+" min":"No wait";draw();}
  submitWith(byId("form-wl"),box,async()=>{const r=await api("joinWait",{name:byId("wl-name").value,party:Number(byId("wl-party").value),requestId:key});
    key=crypto.randomUUID();notice(box,"ok","You are on the list. Your number is #"+r.id+".");filter.value="Waiting";await load();});
  filter.onchange=draw;await load();refreshOnFocus(load);
}
start().catch(failPage);
