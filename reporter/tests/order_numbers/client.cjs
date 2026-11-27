const fs=require('node:fs');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const {webcrypto}=require('node:crypto');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../manuelle_bestellung.php'),'utf8');
const script=source.split('<script>')[1].split('</script>')[0]
  .replace(/<\?= e\(csrfToken\(\)\) \?>/g,'fixture-csrf').replace(/<\?= \$itemsJson \?>/g,'[]');
new vm.Script(script); // Compile the entire actual embedded script.
const submit=script.slice(script.indexOf('async function submitOrder()'));
const fields=new Map(), storage=new Map(), requests=[];
const field=id=>{
  if(!fields.has(id)) fields.set(id,{value:'Fixture',checked:false,disabled:false,innerHTML:'',focus(){}});
  return fields.get(id);
};
const context={
  document:{getElementById:field,querySelector:()=>({value:'VORKASSE'})},
  sessionStorage:{getItem:k=>storage.get(k)||null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)},
  crypto:webcrypto, FormData, Uint8Array, CSRF:'fixture-csrf',
  cart:{A:{item:{name:'Fixture',item_id:'A',price:0},qty:1}},
  alert:()=>{throw Error('Unexpected validation failure');},
  runAddressCheckBeforeSubmit:async()=>({choice:'original',selected:{address:'Fixture 1',postCode:'12345',city:'Test',regionCode:'DE'}}),
  escHtml:s=>s, renderCart:()=>{},
  fetch:async(url,{body})=>{
    requests.push(body.get('order_request_key'));
    if(requests.length===1) throw Error('Simulated lost response');
    return {json:async()=>({ok:true,inserted:1,identifikation:'M2020-000001',replayed:requests.length===2})};
  }
};
vm.createContext(context);vm.runInContext(submit,context);
(async()=>{
 await context.submitOrder();
 assert.match(requests[0],/^[a-f0-9]{32}$/);
 assert.equal(storage.get('dhs-manual-order-request'),requests[0],'Uncertain response keeps request key');
 // A page reload redefines the actual function; the tab storage persists.
 vm.runInContext(submit,context);
 await context.submitOrder();
 assert.equal(requests[1],requests[0],'Retry after reload uses same key');
 assert.equal(storage.size,0,'Confirmed success ends the operation');
 context.cart.A={item:{name:'Fixture',item_id:'A',price:0},qty:1};
 await context.submitOrder();
 assert.notEqual(requests[2],requests[0],'New manual order gets a new key');
 console.log('Embedded JavaScript syntax and request-key retry/reload/new-order checks passed.');
})().catch(e=>{console.error(e);process.exit(1);});
