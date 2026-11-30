import {api,byId,element,feedback,money,notice,rows} from "./ui.js";
import {failPage,shell,submitWith} from "./common.js";
async function start(){
  await shell("staff-profile"); const box=feedback(), clockIn=byId("btn-clock-in"),clockOut=byId("btn-clock-out"),reason=byId("sr-reason");
  const label=element("label","Break minutes "),pause=element("input");pause.type="number";pause.min=0;pause.value=0;label.append(pause);clockOut.after(label);
  async function load(){
    const {employee:e,roles,shifts,entries,requests,tips}=await api("profile"), active=entries.find(t=>!t.clock_out);
    byId("ep-name").textContent=e.employee_name;byId("ep-meta").textContent="Employee #"+e.employee_id+" · Hired "+e.hire_date;
    byId("ep-roles").textContent=roles.join(" · ");byId("ep-clock-status").textContent=active?"Clocked in · "+active.clock_in:"Clocked out";
    clockIn.disabled=!!active;clockOut.disabled=!active;label.hidden=!active;
    byId("ep-hours").textContent=(entries.reduce((sum,t)=>sum+Number(t.work_seconds||0),0)/3600).toFixed(2)+" h";byId("ep-tips-sum").textContent="Allocated tips "+money(tips);
    const shiftRows=shifts.map(s=>{const actual=entries.filter(t=>t.shift_id===s.shift_id);return ["#"+s.shift_id,s.role_name,s.scheduled_start+" – "+s.scheduled_end,
      actual.map(t=>t.clock_in+" – "+(t.clock_out||"Open")).join(", "),actual.reduce((v,t)=>v+Number(t.break_minutes),0)+" min",s.shift_status];});
    rows("ep-shifts-tbody",[...entries.filter(t=>!t.shift_id).map(t=>["—","Unscheduled","—",t.clock_in+" – "+(t.clock_out||"Open"),t.break_minutes+" min",t.clock_out?"Completed":"In progress"]),...shiftRows]);
    byId("sr-list").replaceChildren(...requests.map(r=>element("p",r.kind+" · "+r.detail+" · "+r.status)));
  }
  for(const [btn,direction] of [[clockIn,"in"],[clockOut,"out"]])btn.onclick=async()=>{btn.disabled=true;try{await api("clock",{direction,break:pause.value});pause.value=0;await load();}catch(e){notice(box,"danger",e.message);btn.disabled=false;}};
  submitWith(byId("form-staff-req"),box,async()=>{await api("request",{kind:byId("sr-type").value,detail:reason.value});reason.value="";await load();});
  await load();document.querySelector(".app-shell").hidden=false;
}
start().catch(failPage);
