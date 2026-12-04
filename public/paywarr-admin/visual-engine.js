(()=>{'use strict';
const charts=new Map(),seen=new WeakSet(),reduce=matchMedia('(prefers-reduced-motion: reduce)');
const palette=['#55d9aa','#91b9ff','#ffc66d','#f08090','#7794b8'];
const icons={Media:'play-circle',Finance:'wallet',Customers:'users',Subscriptions:'layers',Paywarr:'ticket',Support:'headset',System:'settings'};
function chart(source,kind){
 if(!window.echarts||!source.getClientRects().length)return;
 const data=kind==='growth'?[...source.querySelectorAll(':scope > div[title]')].map(n=>({name:n.title.split(':')[0],value:Number(n.querySelector('span')?.textContent)})):[...source.querySelectorAll('.wa-data-row')].map(n=>({name:n.querySelector('span')?.textContent.trim(),value:Number(n.querySelector('strong')?.textContent)}));
 if(!data.length||data.some(d=>!d.name||!Number.isFinite(d.value)))return;
 let entry=charts.get(source);if(!entry){const host=document.createElement('div');host.className='wa-echart';source.after(host);const instance=echarts.init(host);const observer=new ResizeObserver(()=>instance.resize());observer.observe(host);entry={host,instance,observer};charts.set(source,entry)}
 const signature=JSON.stringify(data);if(entry.signature===signature)return;entry.signature=signature;
 const common={animation:!reduce.matches,animationDuration:650,color:palette,tooltip:{trigger:kind==='growth'?'axis':'item',confine:true},textStyle:{color:'#aabbd4'}};
 entry.instance.setOption(kind==='growth'?{...common,grid:{left:32,right:12,top:15,bottom:30},xAxis:{type:'category',data:data.map(d=>d.name),axisLabel:{color:'#aabbd4'}},yAxis:{type:'value',minInterval:1,splitLine:{lineStyle:{color:'#29384e'}}},series:[{type:'bar',data:data.map(d=>d.value),itemStyle:{color:'#91b9ff',borderRadius:[5,5,0,0]}}]}:{...common,series:[{type:'pie',radius:['52%','78%'],data,label:{color:'#c7d7ed'},avoidLabelOverlap:true}]},true);
 source.classList.add('wa-chart-enhanced');
}
function refresh(){
 for(const [source,e] of charts)if(!source.isConnected||!e.host.isConnected){e.observer.disconnect();e.instance.dispose();charts.delete(source);source.classList.remove('wa-chart-enhanced')}
 document.querySelectorAll('.wa-v10 .wa-growth,#wa-studio-editor .wa-growth').forEach(n=>chart(n,'growth'));
 document.querySelectorAll('.wa-v10 .wa-legend,#wa-studio-editor .wa-legend').forEach(n=>chart(n,'pie'));
 document.querySelectorAll('.wa-studio-source').forEach(n=>{if(!n.querySelector('[data-lucide],.lucide')){const i=document.createElement('i');i.setAttribute('data-lucide',icons[n.dataset.category]||'layout-grid');n.prepend(i)}});
 window.lucide?.createIcons();
 document.querySelectorAll('.wa-v10 .wa-metric,.wa-v10 .wa-detail,#wa-studio-editor .grid-stack-item-content').forEach(n=>{if(seen.has(n)||!n.getClientRects().length)return;seen.add(n);if(!reduce.matches)window.Motion?.animate(n,{opacity:[0.55,1]},{duration:.3})});
}
let pending=false;function schedule(){if(pending)return;pending=true;requestAnimationFrame(()=>{pending=false;refresh()})}
function init(){schedule();new MutationObserver(records=>{if(records.some(r=>[...r.addedNodes,...r.removedNodes].some(n=>n.nodeType===1&&!n.closest?.('.wa-echart')&&!n.matches?.('.lucide,.wa-echart'))))schedule()}).observe(document.body,{childList:true,subtree:true});document.addEventListener('livewire:navigated',schedule);document.addEventListener('click',schedule)}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();