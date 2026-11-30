import {api,byId,element,feedback,lookupNumber,money,notice,rows,taskButton} from "./ui.js";
import {failPage,link,shell} from "./common.js";
import {field,form,localDate} from "./forms.js";
async function start(){
  await shell("manager-dashboard");const box=feedback(),today=localDate();
  let dates={},page=1,sequence=0;
  const selector=form("Reporting period",[field("from","Start date","date"),field("startTime","Start time","time","00:00"),
    field("to","End date","date"),field("endTime","Through time","time","23:59")],"Apply dates",box,async v=>{dates=v;page=1;await load();});
  box.after(selector);
  function chart(id,data,label,amount,format){
    const target=byId(id),max=Math.max(...data.map(n=>Number(n[amount])),1);
    target.replaceChildren(...data.map(n=>{const row=element("div",undefined,"stack"),meter=element("progress");
      meter.value=Number(n[amount]);meter.max=max;row.append(element("span",n[label]+" · "+format(n[amount])),meter);return row;}));
    if(!data.length)target.textContent="No activity in this period.";
  }
  const search=byId("mgr-ord-search"),searchHint=element("span",undefined,"form-hint");
  searchHint.setAttribute("role","status");search.after(searchHint);
  async function orders(){
    const seq=++sequence,q=lookupNumber(search.value);
    searchHint.textContent="";
    if(q===null){
      searchHint.textContent="Enter an order number, such as #79639.";
      rows("mgr-ord-tbody",[]);byId("orders-prev").disabled=byId("orders-next").disabled=true;byId("orders-page").textContent="";
      return;
    }
    let v;
    try {v=await api("orders",undefined,{page,q,...(q?{}:dates)});}
    catch(error){if(seq===sequence)searchHint.textContent=error.message;return;}
    if(seq!==sequence)return;
    rows("mgr-ord-tbody",v.orders.map(o=>["#"+o.order_id,o.table_number,o.rounds,money(o.total_amount),o.order_status,link("View bill","cashier.html?mode=receipt&order="+o.order_id)]));
    byId("orders-prev").disabled=page<2;byId("orders-next").disabled=!v.more;byId("orders-page").textContent="Page "+page;
  }
  async function load(){
    const d=await api("dashboard",undefined,dates);const exp=d.expenses.reduce((n,e)=>n+Math.round(e.amount*100),0)/100;
    if(!dates.from){
      dates={from:d.from.slice(0,10),to:d.to.slice(0,10),startTime:d.from.slice(11,16),endTime:d.to.slice(11,16)};
      for(const [name,value] of Object.entries(dates))selector.elements.namedItem(name).value=value;
    }
    const values={"m-rev":money(d.sales.revenue),"m-tips":money(d.sales.tips),"m-ords":d.visits.orders+" / "+d.sales.paid,"m-avg-chk":"Average check "+money(d.sales.average_check),
      "m-turn":(d.visits.visits/(d.visits.tables_count||1)).toFixed(2),"m-rate":d.ratings.average_rating?Number(d.ratings.average_rating).toFixed(2)+" / 5":"—",
      "m-rate-cnt":d.ratings.positive+" positive · "+d.ratings.reviews+" reviews","fin-rev":money(d.sales.revenue),"fin-exp":money(exp),"fin-net":money(d.sales.revenue-exp)};
    for(const [id,value] of Object.entries(values))byId(id).textContent=value;
    chart("svg-rev-chart",d.daily,"day","amount",money);chart("pay-method-bars",d.methods,"method","amount",money);chart("top-dishes-bars",d.popular,"item_name","portions",v=>v+" sold");
    rows("fin-exp-tbody",d.expenses.map(e=>[e.expense_date,e.description,money(e.amount)]));
    byId("mgr-reviews-box").replaceChildren(...d.reviews.map(r=>{const row=element("div",undefined,"stack"),reply=element("input");reply.placeholder="Reply to this review";reply.setAttribute("aria-label","Reply to review #"+r.review_id);reply.value=r.reply||"";
      row.append(element("strong","#"+r.review_id+" · "+r.rating+"/5"),element("span",r.comment),reply,taskButton("Save reply",async()=>{await api("reply",{id:r.review_id,reply:reply.value});notice(box,"ok","Reply saved.");},box));return row;}));
    await orders();
  }
  search.inputMode="numeric";let timer;
  search.oninput=()=>{clearTimeout(timer);sequence++;page=1;timer=setTimeout(orders,180);};
  for(const [id,step] of [["orders-prev",-1],["orders-next",1]])byId(id).onclick=()=>{page+=step;orders();};
  let key=crypto.randomUUID();const entry=form("Record an expense",[field("date","Expense date","date",today),field("description","Description"),field("amount","Amount","number")],"Record expense",box,
    async (v,f)=>{await api("expense",{...v,requestId:key});key=crypto.randomUUID();f.reset();f.elements.date.value=today;notice(box,"ok","Expense recorded.");await load();});
  entry.addEventListener("input",()=>key=crypto.randomUUID());byId("fin-exp-tbody").closest("section").append(entry);
  await load();document.querySelector(".app-shell").hidden=false;
}
start().catch(failPage);
