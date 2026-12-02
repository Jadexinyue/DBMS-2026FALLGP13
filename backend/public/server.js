import {shell,failPage,link} from "./common.js";
import {api,byId,button,dishThumb,element,money,controls,feedback,notice,taskButton,refreshOnFocus} from "./ui.js";
async function start(){
  const {user}=await shell("server"), box=feedback();
  let dishes=new Map(), menuSnapshot="";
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
    for(const [id,qty] of cart){const dish=dishes.get(Number(id));count+=qty;
      const label=element("div",undefined,"dish-cell"),thumb=dishThumb(id,dish.item_name,dish.has_image,dish.image_version);
      if(thumb)label.append(thumb);label.append(element("span",dish.item_name+" × "+qty));
      draftList.append(controls(label,button("−",()=>change(id,-1)),button("+",()=>change(id,1))));}
    byId("pos-draft-cnt").textContent=count+" items";send.disabled=busy||!count||!current||current.order_status==="Paid";
  }
  function draw(){
    const bar=byId("active-tables-bar");bar.replaceChildren();
    for(const t of data.tables)bar.append(button(t.table_number,()=>{if(!busy){table=t.table_id;load().catch(failPage);}},"btn btn-sm "+(t.table_id===table?"btn-primary":"btn-secondary")));
    desk.replaceChildren(element("h3",current?current.table_number+" · Visit #"+current.session_id:"Select an occupied table"));
    if(current?.order_id)desk.append(link("Bill #"+current.order_id,"cashier.html?order="+current.order_id,"btn btn-sm btn-secondary"));
    for(const i of data.lines){
      const dish=dishes.get(Number(i.menu_item_id));
      const label=element("div",undefined,"dish-cell"),thumb=dishThumb(i.menu_item_id,i.item_name,dish?.has_image,dish?.image_version);
      if(thumb)label.append(thumb);
      label.append(element("span",i.item_name+" · "+money(i.unit_price)+" · "+i.item_status+" · "+i.channel+" #"+i.sub_order_id+" · "+i.submitted_at,"dish-text"));
      const line=controls(label);
      if(i.item_status==="QUEUED"&&current.order_status==="Open")line.append(taskButton("Cancel item",()=>advance(i.order_item_id,"CANCELLED"),box));
      desk.append(line);
    }
    byId("ready-count-badge").textContent=data.ready.length+" ready";const ready=byId("ready-items-row");ready.replaceChildren();
    for(const i of data.ready){
      const dish=dishes.get(Number(i.menu_item_id)),thumb=dishThumb(i.menu_item_id,i.item_name,dish?.has_image,dish?.image_version);
      const act=taskButton(i.table_number+" · "+i.item_name+" · Mark served",()=>advance(i.order_item_id,"SERVED"),box);
      ready.append(thumb?controls(thumb,act):act);
    }
    if(!data.ready.length)ready.textContent="No dishes ready to serve.";
    drawMenu();renderDraft();
  }
  async function advance(id,target){await api("serviceItem",{id,target});notice(box,"ok",target==="SERVED"?"Dish marked served.":"Item cancelled.");await load();}
  function drawMenu(){const list=byId("pos-menu-list");list.replaceChildren();
    const search=byId("pos-menu-search").value.toLowerCase();
    for(const m of dishes.values()){
      if(!m.item_name.toLowerCase().includes(search))continue;
      const add=button("+ Add",()=>change(m.menu_item_id,1));add.dataset.id=m.menu_item_id;
      add.disabled=busy||!current||current.order_status==="Paid"||m.availability!=="Available";
      const info=element("div",undefined,"dish-cell"),text=element("div",undefined,"dish-text");
      const thumb=dishThumb(m.menu_item_id,m.item_name,m.has_image,m.image_version);if(thumb)info.append(thumb);
      text.append(element("strong",m.item_name),element("div",money(m.current_price)+(m.availability==="Available"?"":" · "+m.availability),"form-hint"));
      info.append(text);
      const row=element("div",undefined,"pos-dish-row");row.append(info,add);
      list.append(row);}}
  async function load(force=false){const version=++seq;
    const [result,menu]=await Promise.all([api("server",undefined,table?{table}:{}),api("menu")]);
    if(version!==seq)return;
    const nextMenu=JSON.stringify(menu.items);
    if(!force&&nextMenu===menuSnapshot&&JSON.stringify(result)===JSON.stringify(data))return;
    if(nextMenu!==menuSnapshot){
      dishes=new Map(menu.items.map(m=>[Number(m.menu_item_id),m]));
      menuSnapshot=nextMenu;
    }
    data=result;table=data.selected;const chosen=data.tables.find(t=>t.table_id===table);
    const changed=current?.session_id!==chosen?.session_id;current=chosen;if(changed)loadCart();draw();}
  send.onclick=async()=>{if(send.disabled)return; busy=true;send.disabled=true;try{key??=crypto.randomUUID();persist();
    const r=await api("posRound",{table,visit:current.session_id,items:[...cart].map(([id,qty])=>({id,qty})),note:note.value,requestId:key});
    cart.clear();note.value="";key=null;persist();notice(box,"ok","Round #"+r.round+" sent to the kitchen.");}
    catch(e){notice(box,"danger",e.message);}finally{busy=false;await load(true).catch(failPage);}};
  note.oninput=()=>{key=null;persist();};byId("pos-menu-search").oninput=drawMenu;
  await load();document.querySelector(".app-shell").hidden=false;refreshOnFocus(()=>busy?Promise.resolve():load());
}
start().catch(failPage);
