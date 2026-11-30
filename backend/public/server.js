import {shell,failPage,link} from "./common.js";
import {api,byId,button,element,money,controls,feedback,notice,taskButton,refreshOnFocus} from "./ui.js";
async function start(){
  const {user}=await shell("server"), menu=await api("menu"), box=feedback();
  const desk=byId("pos-order-detail"), draftList=byId("pos-draft-list"),note=byId("pos-note"),send=byId("btn-pos-submit");
  byId("pos-emp-sel").replaceChildren(new Option(user.name,user.id));byId("pos-emp-sel").disabled=true;
  let table=Number(new URLSearchParams(location.search).get("table"))||0, current=null, data, cart=new Map(),key=null, busy=false,seq=0;
  function draftKey(){return "smartdine.pos."+user.id+"."+current?.session_id;}
  function persist(){if(current)sessionStorage.setItem(draftKey(),JSON.stringify({cart:[...cart],note:note.value,key}));}
  function loadCart(){
    const saved=JSON.parse(sessionStorage.getItem(draftKey())||"null");cart=new Map(saved?.cart||[]);note.value=saved?.note||"";key=saved?.key||null;
  }
  function change(id,n){if(busy)return;const qty=(cart.get(id)||0)+n;if(qty>99)return; if(qty>0)cart.set(id,qty);else cart.delete(id);
    key=null;persist();renderDraft();}
  function renderDraft(){
    draftList.replaceChildren();let count=0;
    for(const [id,qty] of cart){const dish=menu.items.find(m=>m.menu_item_id===id);count+=qty;
      draftList.append(controls(element("span",dish.item_name+" × "+qty),button("−",()=>change(id,-1)),button("+",()=>change(id,1))));}
    byId("pos-draft-cnt").textContent=count+" items";send.disabled=busy||!count||!current||current.order_status==="Paid";
  }
  function draw(){
    const bar=byId("active-tables-bar");bar.replaceChildren();
    for(const t of data.tables)bar.append(button(t.table_number,()=>{if(!busy){table=t.table_id;load().catch(failPage);}},"btn btn-sm "+(t.table_id===table?"btn-primary":"btn-secondary")));
    desk.replaceChildren(element("h3",current?current.table_number+" · Visit #"+current.session_id:"Select an occupied table"));
    if(current?.order_id)desk.append(link("Bill #"+current.order_id,"cashier.html?order="+current.order_id,"btn btn-sm btn-secondary"));
    for(const i of data.lines){
      const line=controls(element("span",i.item_name+" · "+money(i.unit_price)+" · "+i.item_status+" · "+i.channel+" #"+i.sub_order_id+" · "+i.submitted_at));
      if(i.item_status==="QUEUED"&&current.order_status==="Open")line.append(taskButton("Cancel item",()=>advance(i.order_item_id,"CANCELLED"),box));
      desk.append(line);
    }
    byId("ready-count-badge").textContent=data.ready.length+" ready";const ready=byId("ready-items-row");ready.replaceChildren();
    for(const i of data.ready)ready.append(taskButton(i.table_number+" · "+i.item_name+" · Mark served",()=>advance(i.order_item_id,"SERVED"),box));
    if(!data.ready.length)ready.textContent="No dishes ready to serve.";
    drawMenu();renderDraft();
  }
  async function advance(id,target){await api("serviceItem",{id,target});notice(box,"ok",target==="SERVED"?"Dish marked served.":"Item cancelled.");await load();}
  function drawMenu(){const list=byId("pos-menu-list");list.replaceChildren();
    for(const m of menu.items.filter(m=>m.item_name.toLowerCase().includes(byId("pos-menu-search").value.toLowerCase()))){
      const add=button("+ Add",()=>change(m.menu_item_id,1));add.dataset.id=m.menu_item_id;
      add.disabled=busy||!current||current.order_status==="Paid"||m.availability!=="Available";
      list.append(controls(element("span",m.item_name+" · "+money(m.current_price)),add));}}
  async function load(){const version=++seq;const result=await api("server",undefined,table?{table}:{});if(version!==seq)return;
    data=result;table=data.selected;const chosen=data.tables.find(t=>t.table_id===table);
    const changed=current?.session_id!==chosen?.session_id;current=chosen;if(changed)loadCart();draw();}
  send.onclick=async()=>{if(send.disabled)return; busy=true;send.disabled=true;try{key??=crypto.randomUUID();persist();
    const r=await api("posRound",{table,visit:current.session_id,items:[...cart].map(([id,qty])=>({id,qty})),note:note.value,requestId:key});
    cart.clear();note.value="";key=null;persist();notice(box,"ok","Round #"+r.round+" sent to the kitchen.");}
    catch(e){notice(box,"danger",e.message);}finally{busy=false;await load().catch(failPage);}};
  note.oninput=()=>{key=null;persist();};byId("pos-menu-search").oninput=drawMenu;
  await load();document.querySelector(".app-shell").hidden=false;refreshOnFocus(()=>busy?Promise.resolve():load());
}
start().catch(failPage);
