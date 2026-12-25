'use strict';
// Exercise the deployed selector script with a minimal DOM and isolated POST responses.
const assert = require('node:assert/strict');
const wait = () => new Promise(resolve => setTimeout(resolve, 280));
const field = (value='') => ({
    value, listeners:{}, addEventListener(name,cb) { this.listeners[name]=cb; },
    fire(name) { this.listeners[name]({preventDefault(){}}); }
});
const form = field();
const price = {};
form.parentElement = {querySelector:()=>price};
form.elements = {action:field('promo_preview'),_csrf:field('fixture'),operation:field('buy'),campaign:field(),at:field(),
    current_password:field('must-never-be-sent'),code:field('not-a-token')};
const boxes = ['user','server','product'].map((picker,i)=>{
    const select = field();
    select.add = option => { select.last = option; };
    const parts = {input:field(),select,small:{}};
    form.elements[['uid','server','sku'][i]]=select;
    return {dataset:{picker},closest:()=>form,querySelector:k=>parts[k],...parts};
});
form.querySelectorAll=()=>boxes;
form.checkValidity=()=>boxes.every(b=>b.select.value!=='');
global.document={querySelector:()=>({lang:'en'}),querySelectorAll:()=>boxes};
global.Option=class { constructor(label,value) { this.label=label; this.value=value; } };
const calls=[];
global.fetch=async (url,opts)=>{
    const data=Object.fromEntries(opts.body);
    calls.push(data);
    const result=data.action==='promo_quote'?{price:'100000 - 3000 = 97000'}:[{label:data.kind,id:data.server||'test'}];
    return {ok:true,json:async()=>result};
};
require('../../panel/js/promotions.js');
(async()=>{
    const [user,server,product]=boxes;
    await wait();
    assert.equal(calls.length,2);
    user.input.value='Ali';
    user.input.fire('input');
    await wait();
    assert.equal(calls.at(-1).q,'Ali');
    user.select.value='71';
    user.select.fire('change');
    server.select.value='North';
    server.select.fire('change');
    await wait();
    assert.equal(product.select.last.value,'North');
    assert.equal(calls.at(-1).uid,'71');
    product.select.value='P';
    product.select.fire('change');
    await wait();
    assert.equal(price.textContent,'100000 - 3000 = 97000');
    server.select.value='West';
    server.select.fire('change');
    assert.equal(product.select.value,'');
    assert.equal(price.textContent,'');
    await wait();
    assert.equal(product.select.last.value,'West');
    assert(calls.every(data=>data._csrf==='fixture' && !('current_password' in data) && !('code' in data)));
    console.log('Campaign picker checks passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
