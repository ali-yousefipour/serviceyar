const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const src=fs.readFileSync('frontend/assets/operations.js','utf8');
const code=src.slice(src.indexOf('async function adminReportsPage('),src.indexOf('\nfunction render(){',src.indexOf('async function adminReportsPage(')));
function element(){return {children:[],value:'',append(...x){this.children.push(...x)},prepend(x){this.children.unshift(x)},replaceChildren(...x){this.children=x},querySelector(){return this.select||(this.select=element())}}}
async function test(){
 let admin=true,resolveOptions,resolveReport,loads=0;
 const root=element(),category=element();category.dispatchEvent=()=>{};
 const ctx={pageToken:1,location:{hash:'#reports/supervision'},isPlatformAdminSession:()=>admin,document:{createElement:element},esc:String,$:id=>id==='content'?root:category,Event:class{},api:()=>new Promise(r=>resolveOptions=r),reportsPage:()=>{loads++;return new Promise(r=>resolveReport=r)},currentAgency:null};
 vm.createContext(ctx);vm.runInContext(code,ctx);
 let p=ctx.adminReportsPage(1,'supervision');resolveOptions({companies:[{id:1,name:'A'},{id:2,name:'B'}],supervisionReady:true});await p;
 assert.equal(ctx.currentAgency,null,'Never silently choose a tenant');
 let panel=root.children[0],select=panel.querySelector();select.value='2';let change=select.onchange();assert.equal(ctx.currentAgency.id,2);resolveReport();await change;assert.equal(category.value,'supervision');
 select.value='999';await select.onchange();assert.equal(ctx.currentAgency,null);assert.equal(loads,1,'Unknown company must not execute a report');
 p=ctx.adminReportsPage(1);ctx.pageToken=2;resolveOptions({companies:[]});await p;assert.equal(root.children[0],panel,'Stale options must not replace active page');
 admin=false;await ctx.adminReportsPage(2);assert.equal(loads,1,'Company users never enter admin report flow');
 assert(src.includes('href="#reports/supervision"'));assert(src.includes("key==='reports'?adminReportsPage(token,action)"));
 console.log('Admin reporting: explicit tenant, invalid tenant, stale response, role guard and supervision discovery PASS');
}
test().catch(e=>{console.error(e);process.exitCode=1});
