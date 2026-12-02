import {api,byId,button,controls,dishThumb,element,feedback,money,notice,options,pager,rows,taskButton} from "./ui.js";
import {failPage,shell,submitWith} from "./common.js";
import {field,form} from "./forms.js";
async function start(){
  const {user,csrf}=await shell("manager-ops"),box=feedback(),editors={},imgVer=new Map();let data,memberPage=1;
  for(const name of ["menu","emp","tbl","mem"]){editors[name]=element("div");byId("pane-"+name).prepend(editors[name]);}
  function tab(name){for(const b of document.querySelectorAll("#ops-tabs [data-t]")){b.classList.toggle("active",b.dataset.t===name);byId("pane-"+b.dataset.t).style.display=b.dataset.t===name?"":"none";}}
  for(const b of document.querySelectorAll("#ops-tabs [data-t]"))b.onclick=()=>tab(b.dataset.t);
  const pairs=(list,id,name)=>list.map(r=>[r[id],r[name]]);
  const states=list=>list.map(v=>[v,v]);
  function edit(pane,title,fields,extra,convert=x=>x){
    const editor=editors[pane];const f=form(title,fields,"Save",box,async v=>{const r=await api("manage",{...extra,...convert(v)});editor.replaceChildren();notice(box,"ok",title+" saved.");await load();return r;});
    f.append(button("Close",()=>editor.replaceChildren()));editor.replaceChildren(f);f.querySelector("input,select")?.focus();return f;
  }
  function menuForm(m={}){
    const fields=[field("name","Dish name","text",m.item_name),field("category","Category",pairs(data.categories,"category_id","category_name"),m.category_id),
      field("station","Preparation station",pairs(data.stations,"station_id","station_name"),m.station_id),field("price","Current price","number",m.current_price),
      field("status","Availability",states(["Available","Suspended","Unavailable"]),m.availability)];
    edit("menu",m.menu_item_id?"Edit dish":"Add dish",fields,{type:"menu",id:m.menu_item_id});
    if(m.menu_item_id){const file=field("image","Menu image","file"),preview=element("div",undefined,"dish-preview-box");
      preview.setAttribute("aria-live","polite");
      function drawPreview(version=imgVer.get(m.menu_item_id)){
        if(!m.has_image){
          preview.replaceChildren(element("span","No image stored in database yet.","form-hint"));
          return;
        }
        const img=element("img",undefined,"dish-preview-img");
        const caption=element("span","Loading image…","form-hint");
        img.alt=m.item_name||"";
        img.onload=()=>{caption.textContent="Current database image";};
        img.onerror=()=>{
          if(!preview.contains(img))return;
          preview.replaceChildren(element("span","The saved image could not be loaded.","form-hint"),
            button("Retry image",()=>drawPreview(Date.now())));
        };
        preview.replaceChildren(img,caption);
        img.src="dish-image.php?id="+m.menu_item_id+(version?"&v="+version:"");
      }
      drawPreview();
      file.firstElementChild.accept="image/webp,image/jpeg,image/png";
      const upload=form("Replace dish image",[file],"Upload image",box,async(_,f)=>{const body=new FormData(f);body.append("id",m.menu_item_id);
        const res=await fetch("menu-image.php",{method:"POST",headers:{"X-CSRF-Token":csrf},body});const r=await res.json();
        if(!res.ok)throw new Error(r.error);imgVer.set(m.menu_item_id,Date.now());m.has_image=1;drawPreview();
        notice(box,"ok","Menu image saved.");f.reset();await load();});
      upload.firstElementChild.after(preview);editors.menu.append(upload);}
  }
  function employeeForm(e){
    const roles=data.qualifications.filter(q=>q.employee_id===e.employee_id).map(q=>q.role_id);
    const selected=field("roles","Qualified roles",pairs(data.roles,"role_id","role_name")),multi=selected.querySelector("select");multi.multiple=true;
    for(const o of multi.options)o.selected=roles.includes(Number(o.value));
    edit("emp","Edit employee",[field("name","Name","text",e.employee_name),field("status","Employment",states(["Active","Inactive","Terminated"]),e.employment_status),
      field("supervisor","Supervisor",[["0","No supervisor"],...pairs(data.staff.filter(p=>p.employee_id!==e.employee_id),"employee_id","employee_name")],e.supervisor_id||"0"),selected],
      {type:"employee",id:e.employee_id},v=>({...v,roles:[...multi.selectedOptions].map(o=>o.value)}));
  }
  const menuControls=controls(button("Add dish",()=>menuForm()),button("Add category",()=>edit("menu","Add category",[field("name","Category name")],{type:"category"})),
    button("Add station",()=>edit("menu","Add preparation station",[field("name","Station name")],{type:"station",status:"Active"})),
    button("Station settings",()=>{const parent=editors.menu;parent.replaceChildren(...data.stations.map(s=>controls(element("span",s.station_name+" · "+s.station_status),
      taskButton(s.station_status==="Active"?"Deactivate":"Activate",async()=>{await api("manage",{type:"station",id:s.station_id,status:s.station_status==="Active"?"Inactive":"Active"});parent.replaceChildren();await load();},box))));}));
  editors.menu.before(menuControls);
  editors.emp.before(button("Kitchen station assignment",()=>{const staff=data.staff.filter(e=>data.qualifications.filter(q=>q.employee_id===e.employee_id).some(q=>["Line Cook","Pastry Chef","Bartender","General Manager","Shift Supervisor"].includes(data.roles.find(r=>r.role_id===q.role_id)?.role_name)));
    const f=edit("emp","Kitchen station assignment",[field("id","Employee",pairs(staff,"employee_id","employee_name")),field("station","Station",pairs(data.stations,"station_id","station_name")),
      field("assigned","Assignment",[["yes","Assigned"],["no","Unassigned"]])],{type:"assignment"},v=>({...v,assigned:v.assigned==="yes"}));
    const assigned=()=>{f.elements.assigned.value=data.assignments.some(r=>r.employee_id==f.elements.id.value&&r.station_id==f.elements.station.value)?"yes":"no";};f.elements.id.onchange=f.elements.station.onchange=assigned;assigned();}));
  const slotPanel=element("div",undefined,"stack");byId("pane-tbl").append(slotPanel);
  function slotForm(s={}){edit("tbl","Reservation capacity",[field("time","Service time","time",s.service_time?.slice(0,5)),field("capacity","Guests per slot (0 closes the slot)","number",s.capacity??40)],{type:"slot"});}
  const search=element("input");search.type="search";search.placeholder="Name, membership number or phone";search.setAttribute("aria-label",search.placeholder);byId("mem-summary-badges").before(search);
  const memberBar=element("div");byId("pane-mem").append(memberBar);const pages=pager(memberBar,n=>{memberPage+=n;loadMembers().catch(failPage);});
  async function loadMembers(){const r=await api("members",undefined,{page:memberPage,q:search.value.trim()});byId("mem-summary-badges").textContent=r.summary.map(s=>s.member_status+" "+s.n).join(" · ");
    rows("ops-mem-tbody",r.members.map((m,i)=>[(memberPage-1)*25+i+1,"#"+m.membership_id,m.name,m.phone,
      button(m.member_status==="Active"?"Standard":m.member_status,()=>edit("mem","Edit member status",[field("status","Status",states(["Active","Suspended","Inactive"]),m.member_status)],{type:"member",id:m.membership_id})),
      m.points_balance,m.joined_at]));pages(memberPage,r.more);}
  search.onchange=()=>{memberPage=1;loadMembers().catch(failPage);};
  async function attendance(){const id=byId("attendance-employee").value;if(!id)return;
    const {entries}=await api("attendance",undefined,{employee:id});rows("attendance-rows",entries.map(t=>[t.shift_id?"#"+t.shift_id:"Unscheduled",t.clock_in,t.clock_out||"Open",t.break_minutes,t.hours??"—"]));}
  function shiftRoles(){const id=byId("shift-employee").value;const roles=data.roles.filter(r=>data.qualifications.some(q=>q.employee_id==id&&q.role_id===r.role_id));
    options(byId("shift-role"),pairs(roles,"role_id","role_name"));byId("shift-list").textContent=(data.shifts||[]).filter(s=>s.employee_id==id).map(s=>"#"+s.shift_id+" · "+s.scheduled_start+" – "+s.scheduled_end+" · "+s.shift_status).join(" | ");}
  byId("attendance-employee").onchange=()=>attendance().catch(failPage);byId("shift-employee").onchange=shiftRoles;
  submitWith(byId("shift-form"),box,async()=>{const r=await api("schedule",{employee:byId("shift-employee").value,role:byId("shift-role").value,start:byId("shift-start").value,end:byId("shift-end").value});byId("shift-result").textContent="Saved shift #"+r.shift;await load();});
  function requests(id,dish){const list=data.requests.filter(r=>["Add item","Remove item","Stock alert","Availability"].includes(r.kind)===dish);
    byId(id).replaceChildren(...list.map(r=>controls(element("span",r.employee_name+" · "+r.subject+" · "+r.detail+" · "+r.status),
      ...(r.status==="Pending"?["Approved","Declined"].map(status=>taskButton(status==="Approved"?"Approve":"Decline",async()=>{await api("decision",{id:r.request_id,status});await load();},box)):[]))));}
  async function load(){
    data=await api("ops");
    rows("ops-menu-tbody",data.menu.map(m=>{
      const cell=element("div",undefined,"dish-cell"),thumb=dishThumb(m.menu_item_id,m.item_name,m.has_image,imgVer.get(m.menu_item_id)||"");
      if(thumb)cell.append(thumb);cell.append(element("strong",m.item_name));
      return [m.menu_item_id,cell,m.category_name,m.station_name,money(m.current_price),m.availability,button("Edit",()=>menuForm(m))];
    }));
    rows("ops-emp-tbody",data.staff.map(e=>[e.employee_id,e.employee_name,data.qualifications.filter(q=>q.employee_id===e.employee_id).map(q=>data.roles.find(r=>r.role_id===q.role_id)?.role_name).join(", "),
      data.staff.find(s=>s.employee_id===e.supervisor_id)?.employee_name,e.employment_status,e.hours,(e.employee_id===101||e.employee_id===user.id)?"Protected account":button("Edit employee",()=>employeeForm(e))]));
    rows("ops-tbl-tbody",data.tables.map(t=>[t.table_number,t.capacity,t.qr_code,t.table_status,t.visits,t.maintenance_status,button("Edit table",()=>edit("tbl",t.table_number,[field("capacity","Capacity","number",t.capacity),
      field("condition","Maintenance",states(["Good","Needs maintenance"]),t.maintenance_status)],{type:"table",id:t.table_id}))]));
    slotPanel.replaceChildren(element("h3","Reservation slots"),controls(...data.slots.map(s=>button(s.service_time.slice(0,5)+" · "+s.capacity+" guests",()=>slotForm(s))),button("Add slot",()=>slotForm())));
    options(byId("attendance-employee"),pairs(data.staff,"employee_id","employee_name"));options(byId("shift-employee"),pairs(data.staff.filter(s=>s.employment_status==="Active"),"employee_id","employee_name"));
    shiftRoles();requests("ops-dr-list",true);requests("ops-sr-list",false);await Promise.all([attendance(),loadMembers()]);
  }
  await load();document.querySelector(".app-shell").hidden=false;
}
start().catch(failPage);
