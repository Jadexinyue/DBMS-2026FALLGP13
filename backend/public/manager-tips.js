import {api,byId,button,element,feedback,lookupNumber,money,notice,pager,rows} from "./ui.js";
import {failPage,shell} from "./common.js";
async function start(){
  await shell("manager-tips");const box=feedback(),list=byId("pool-tbody"),search=element("input"),bar=element("div",undefined,"row");
  search.type="search";search.placeholder="Find pool by number";search.setAttribute("aria-label","Find pool by number");list.closest(".table-wrap").before(search);list.closest(".table-wrap").after(bar);
  let page=1,selected=0,sequence=0,detailVersion=0;
  search.value=new URLSearchParams(location.search).get("id")||"";
  const hint=element("span",undefined,"form-hint");hint.setAttribute("role","status");search.after(hint);
  const pages=pager(bar,n=>{page+=n;load();});
  async function show(){
    const version=++detailVersion;byId("allocate").hidden=true;
    if(!selected){rows("pool-src-tbody",[]);rows("pool-alloc-tbody",[]);byId("pool-detail-title").textContent="Allocation details";
      byId("pool-detail-sub").textContent=byId("allocation-basis").textContent="";return;}
    let data;try{data=await api("poolDetail",undefined,{id:selected});}catch(e){if(version===detailVersion)hint.textContent=e.message;return;}
    if(version!==detailVersion)return;const p=data.pool;
    byId("pool-detail-title").textContent="Tip pool #"+p.pool_id;byId("pool-detail-sub").textContent=p.period_start+" – "+p.period_end+" · Remaining "+money(data.remaining/100);
    rows("pool-src-tbody",data.payments.map(r=>["#"+r.payment_id,"#"+r.order_id,r.method,money(r.tip_amount)]));
    const staff=new Map();
    for(const a of data.allocations){if(!staff.has(a.employee_id))staff.set(a.employee_id,[]);staff.get(a.employee_id).push(a);}
    rows("pool-alloc-tbody",[...staff].map(([id,postings])=>{
      const basis=data.basis.find(w=>w.employee_id===id), details=element("details"), total=postings.reduce((v,a)=>v+Math.round(a.amount*100),0);
      details.append(element("summary",postings.length+" posting"+(postings.length===1?"":"s")));
      for(const a of postings)details.append(element("p","#"+a.allocation_id+" · "+a.allocated_at+" · "+money(a.amount)+
        (a.weighted_minutes?" · "+Number(a.weighted_minutes).toFixed(2)+" / "+Number(a.total_minutes).toFixed(2)+" min · distributable "+money(a.pool_remainder):"")));
      return [details,postings[0].employee_name,basis?.roles||"Recorded allocation",money(total/100)];
    }));
    byId("allocation-basis").textContent="Eligible completed service time, net of breaks: "+(data.basis.map(b=>b.employee_name+" ("+b.roles+") "+Number(b.minutes).toFixed(2)+" min").join(" · ")||"None");
    byId("allocate").hidden=!(p.ended&&data.remaining>0&&data.basis.length);
  }
  async function load(){
    const version=++sequence,id=lookupNumber(search.value);detailVersion++;hint.textContent="";byId("allocate").hidden=true;
    if(id===null){hint.textContent="Enter a pool number, such as #6104.";selected=0;rows(list,[]);pages(1,false);await show();return;}
    let r;try{r=await api("pools",undefined,{page,id});}catch(e){if(version===sequence)hint.textContent=e.message;return;}
    if(version!==sequence)return;
    rows(list,r.pools.map(p=>[button("#"+p.pool_id,()=>{selected=p.pool_id;show();}),p.period_start+" – "+p.period_end,money(p.pool_total),money(p.allocated),p.allocatable?"Ready to allocate":Number(p.pool_total)>Number(p.allocated)?"Balance available":"Fully accounted"]));
    if(!r.pools.some(p=>p.pool_id==selected))selected=(r.pools.find(p=>p.allocatable)||r.pools[0])?.pool_id||0;pages(page,r.more);await show();
  }
  let timer;search.oninput=()=>{clearTimeout(timer);sequence++;detailVersion++;byId("allocate").hidden=true;page=1;timer=setTimeout(load,180);};
  search.onchange=()=>{clearTimeout(timer);page=1;load();};byId("allocate").onclick=async e=>{const btn=e.currentTarget;btn.disabled=true;try{const r=await api("allocate",{id:selected});notice(box,"ok",money(r.amount)+" posted to "+r.posted+" employees.");await load();}catch(e){notice(box,"danger",e.message);}finally{btn.disabled=false;}};
  await load();document.querySelector(".app-shell").hidden=false;
}
start().catch(failPage);
