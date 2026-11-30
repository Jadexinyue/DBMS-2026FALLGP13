import {shell,failPage,link} from "./common.js";
import {api,byId,element,money,rows,options,notice} from "./ui.js";
async function start(){
  const params=new URLSearchParams(location.search),mode=params.get("mode")||"staff";
  const self=mode==="self", history=mode==="history", readonly=history||mode==="receipt";
  if(self||history){byId("sd-sidebar").remove();const header=element("div");header.id="sd-header";document.querySelector(".app-shell").before(header);
    const back=document.querySelector(".topbar-actions a");back.href="customer-center.html";back.textContent="My dining";}
  const {user}=await shell("cashier"), box=byId("pay-feedback"), select=byId("order-select"), tip=byId("custom-tip"),redeem=byId("chk-redeem");
  document.querySelector(".topbar h1").textContent=readonly?"Dining receipt":self?"Table checkout":"Checkout";
  let id=params.get("order")||"",view,method="Debit Card",quoted=0,revision=0;
  const confirm=byId("btn-confirm-pay"),member=byId("member-select"),manual=byId("guest-member");
  const selectedMember=()=>byId("guest-member-wrap").hidden?member.value:manual.value.trim();
  function amounts(){
    if(!view?.bill)return 0;
    const subtotal=view.lines.filter(i=>i.item_status!=="CANCELLED").reduce((n,i)=>n+Math.round(Number(i.unit_price)*100),0);
    const eligible=!!user && !readonly && !view.payment && subtotal>=1000 && /^[1-9]\d*$/.test(selectedMember()) &&
      (view.member?Number(view.member.points_balance)>=100:mode==="staff");
    redeem.disabled=!eligible;if(!eligible)redeem.checked=false;
    const paid=view.payment, discount=paid||readonly?Math.round(Number(view.bill.discount_amount)*100):(redeem.checked?1000:0);
    const base=Math.max(0,subtotal-discount),tax=paid||readonly?Math.round(Number(view.bill.tax_amount)*100):Math.round(base*.08);
    quoted=paid||readonly?Math.round(Number(view.bill.total_amount)*100):base+tax;
    const gratuity=paid?Number(paid.tip_amount):Number(tip.value||0);
    for(const [key,value] of Object.entries({"m-subtotal":subtotal/100,"m-discount":discount/100,"m-tax":tax/100,"m-order-total":quoted/100,"m-tip":gratuity,"m-grand":quoted/100+gratuity}))byId(key).textContent=money(value);
    return subtotal;
  }
  async function load(){
    const request=++revision;
    box.replaceChildren();confirm.disabled=true;byId("pay-form-wrap").hidden=true;manual.value="";redeem.checked=false;view=null;
    let result;try{result=await api("bill",undefined,{mode,order:id});}catch(e){if(request===revision)notice(box,"danger",e.message);return;}
    if(request!==revision)return;view=result;const bill=view.bill;
    if(!bill){byId("receipt-empty").hidden=false;byId("pay-action-card").hidden=true;document.querySelector(".grid-main-side")?.setAttribute("hidden","");return;}
    id=bill.order_id;byId("receipt-empty").hidden=true;
    const choices=[...view.choices];if(!choices.some(c=>c.order_id===id))choices.unshift(bill);
    options(select,choices.map(c=>[c.order_id,"#"+c.order_id+" · "+c.table_number+" · "+c.order_status]),false);
    select.value=id;select.disabled=mode!=="staff";byId("rcpt-title").textContent="Receipt for order #"+id;
    byId("rcpt-sub").textContent=bill.table_number+" · Visit #"+bill.session_id;
    byId("rcpt-status-badge").textContent=bill.order_status;
    rows("rcpt-items-tbody",view.lines.map(i=>["#"+i.sub_order_id+" · "+i.channel,i.item_name,i.item_status,money(i.unit_price)]));
    const manualMode=!view.member && (!user||mode==="staff");
    byId("guest-member-wrap").hidden=!manualMode;member.hidden=manualMode;member.previousElementSibling.hidden=manualMode;
    options(member,[["","No rewards account"],...(view.member?[[view.member.membership_id,"Member #"+view.member.membership_id+" · "+view.member.points_balance+" points"]]:[])],false);
    if(view.member)member.value=view.member.membership_id;
    redeem.closest(".form-group").hidden=!user || (!view.member&&mode!=="staff");redeem.checked=false;
    byId("pay-form-wrap").hidden=readonly||!!view.payment||bill.order_status!=="Open";tip.value=view.payment?.tip_amount||"0.00";
    if(view.payment)notice(box,"ok","Payment received · Receipt #"+view.payment.payment_id+" · "+view.payment.method+" · "+view.payment.paid_at+
      (view.points?" · Points earned "+view.points.earned_points+", redeemed "+view.points.redeemed_points:""));
    else if(readonly)notice(box,"info","Payment is pending.");
    amounts();confirm.disabled=!!view.payment||readonly||bill.order_status!=="Open";
  }
  select.onchange=()=>{id=select.value;load().catch(failPage);};
  for(const btn of document.querySelectorAll(".pay-m-btn"))btn.onclick=()=>{method=btn.dataset.m;for(const b of document.querySelectorAll(".pay-m-btn")){b.classList.toggle("btn-primary",b===btn);b.classList.toggle("btn-secondary",b!==btn);}};
  for(const btn of document.querySelectorAll(".tip-pct"))btn.onclick=()=>{tip.value=(Math.round(amounts()*Number(btn.dataset.p))/100).toFixed(2);amounts();};
  tip.oninput=redeem.onchange=amounts;manual.oninput=member.onchange=()=>{redeem.checked=false;amounts();};
  confirm.onclick=async()=>{if(confirm.disabled||!view?.bill)return;confirm.disabled=true;select.disabled=true;try{
    await api("pay",{mode,order:view.bill.order_id,method,tip:tip.value||"0",member:selectedMember(),
      redeem:redeem.checked,quoted:(quoted/100).toFixed(2)});await load();
  }catch(e){notice(box,"danger",e.message);confirm.disabled=false;}finally{select.disabled=mode!=="staff";}};
  await load();document.querySelector(".app-shell").hidden=false;
}
start().catch(failPage);
