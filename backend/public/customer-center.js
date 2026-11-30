import {api,byId,button,element,feedback,money,notice,refreshOnFocus,rows,taskButton} from "./ui.js";
import {failPage,link,shell,submitWith} from "./common.js";
async function start(){
  const {user}=await shell("customer-center"),box=feedback(),modal=byId("rv-modal"),form=byId("form-review"),modalBox=feedback(form);
  const open=v=>{byId("rv-session-id").value=v.session_id;byId("rv-modal-sub").textContent="Visit #"+v.session_id+" · "+v.table_number;byId("rv-comment").value="";modalBox.replaceChildren();modal.classList.add("open");};
  byId("rv-close").onclick=()=>modal.classList.remove("open");
  submitWith(form,modalBox,async()=>{await api("review",{visit:byId("rv-session-id").value,rating:byId("rv-rating").value,comment:byId("rv-comment").value});modal.classList.remove("open");await load();});
  async function load(){
    const {visits,member,points,activeItems}=await api("history"), active=visits.find(v=>v.session_status==="Active");
    byId("cust-name").textContent=user?.role==="guest"?user.name:"Guest";
    byId("cust-meta").textContent=user?.role==="guest"?user.phone:"Visits opened on this browser";
    byId("mem-points").textContent=member?member.points_balance+" points":"—";
    byId("mem-meta").replaceChildren(member?document.createTextNode("Member #"+member.membership_id+" · "+member.member_status):user?.role==="guest"?taskButton("Join rewards",async()=>{await api("joinRewards",{});await load();},box):link("Sign in for rewards","auth.html?next=customer-center"));
    byId("active-sess-title").textContent=active?active.table_number+" · Visit #"+active.session_id:"No active visit";
    byId("active-sess-sub").textContent=active?"Seated "+active.seated_at:"";
    byId("live-order-actions").replaceChildren(...(active?[link("Order at this table","qr-order.html?table="+active.table_id+"&session="+active.session_id,"btn btn-primary")]:[]));
    byId("live-order-body").replaceChildren(...activeItems.map(i=>element("p",i.item_name+" · "+i.item_status+" · "+money(i.unit_price))),...(activeItems.length?[]:[element("p","No active order items.")]));
    rows("hist-orders-tbody",visits.map(v=>[v.order_id?link("#"+v.order_id,"cashier.html?mode="+(v.order_status==="Open"&&v.session_status==="Active"?"self":"history")+"&order="+v.order_id):"—",v.table_number,money(v.total_amount),v.order_status||v.session_status,
      v.review_id?"Reviewed":v.session_status==="Completed"&&v.order_status==="Paid"?button("Write a review",()=>open(v)):"Review after departure"]));
    rows("pts-tbody",points.map(p=>["#"+p.point_txn_id,"#"+p.order_id,p.earned_points,p.redeemed_points,p.earned_points-p.redeemed_points,p.created_at]));
    const reviews=visits.filter(v=>v.review_id);
    byId("reviews-list").replaceChildren(...(reviews.length?reviews.map(v=>element("p",v.rating+"/5 · "+v.comment+(v.reply?" · Manager reply: "+v.reply:""))):[element("p","No reviews yet.")]));
  }
  await load();refreshOnFocus(load);
}
start().catch(failPage);
