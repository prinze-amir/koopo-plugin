const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const elements = {};
function el(extra = {}) { return { ...extra, handlers: {}, addEventListener(k, fn) { this.handlers[k] = fn; }, dispatchEvent() {}, style: {} }; }
const form = el();
const input = elements['[data-koopo-gd-bunny-file]'] = el({ files: [{name:'clip.mp4',type:'video/mp4',size:123}] });
const pick = elements['[data-koopo-gd-bunny-pick]'] = el();
const rights = elements['[data-koopo-gd-bunny-rights]'] = el({checked:false});
const payload = elements['[data-koopo-gd-bunny-payload]'] = el({value:'[]'});
const list = elements['[data-koopo-gd-bunny-list]'] = el();
elements['[data-koopo-gd-bunny-status]'] = el();
elements['[data-koopo-gd-bunny-progress]'] = el();
elements['[data-koopo-gd-bunny-progress-bar]'] = el();
const root = el({getAttribute:()=>JSON.stringify({root:'/api',postId:0,postType:'gd_event'}), querySelector:s=>elements[s],closest:()=>form});
let ready, calls=[], release;
let revokedUrl;
const previewVideo = {videoWidth:640,videoHeight:360,removeAttribute(){},load(){}};
const canvas = {
 getContext:()=>({drawImage:(_,x,y,width,height)=>assert.deepEqual([x,y,width,height],[0,0,320,180])}),
 toDataURL:()=> 'data:image/jpeg;base64,dGVzdA=='
};
const first = new Promise(r=>release=r);
vm.runInNewContext(fs.readFileSync(__dirname+'/../assets/js/koopo-geodir-bunny-video.js','utf8'), {
 document:{addEventListener:(_,fn)=>ready=fn,querySelectorAll:()=>[root],createElement:tag=>tag==='video'?previewVideo:canvas},
 URL:{createObjectURL:()=>'blob:preview',revokeObjectURL:url=>{revokedUrl=url;}},setTimeout,clearTimeout,
 Event:class {},window:{tus:{Upload:class {constructor(file, options){this.options=options;}start(){this.options.onSuccess();}}}},
 fetch: async (url,options)=>{calls.push({url,body:JSON.parse(options.body)});if(url.endsWith('/init')){await first;return {ok:true,json:async()=>({video_id:42,session_token:'secret',upload:{url:'mock',headers:{}}})};}return {ok:true,json:async()=>({video_id:42,session_token:'secret',provider_video_id:'server-guid',status:'processing'})};}
});
(async()=>{
 ready(); input.handlers.change();assert.equal(calls.length,0,'rights required before request');
 rights.checked=true;input.handlers.change();assert.equal(calls[0].body.post_type,'gd_event');
 assert.equal(calls[0].body.rights_confirmation,true);
 previewVideo.onloadeddata();
 assert.match(list.innerHTML,/data:image\/jpeg/,'local thumbnail appears before upload completes');
 assert.equal(revokedUrl,'blob:preview');
 assert.equal(payload.value,'[]','pending preview stays out of submission payload');
 let blocked=false;form.handlers.submit({preventDefault(){blocked=true;},stopImmediatePropagation(){}});assert.ok(blocked,'busy upload blocks form');
 release();for(let i=0;i<8;i++)await new Promise(r=>setImmediate(r));
 assert.equal(calls[1].body.video_id,42);assert.equal(calls[1].body.session_token,'secret');assert.equal(calls[1].body.provider_video_id,undefined);
 assert.match(list.innerHTML,/data:image\/jpeg/,'preview remains while Bunny processes video');
 assert.doesNotMatch(payload.value,/data:image/,'local thumbnail is never submitted');
 assert.equal(JSON.parse(payload.value)[0].video_id,42);assert.equal(pick.disabled,false);
 blocked=false;form.handlers.submit({preventDefault(){blocked=true;},stopImmediatePropagation(){}});assert.equal(blocked,false);
 console.log('PASS uploader rights, event type, busy submission, session completion and canonical payload');
})().catch(e=>{console.error(e);process.exitCode=1;});
