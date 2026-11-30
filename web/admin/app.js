// Confirmation prompts and auto-submitting filters (no inline JS because of the CSP)
document.addEventListener('submit', function (e) {
  var q = e.target.getAttribute('data-confirm');
  if (q && !window.confirm(q)) e.preventDefault();
});
// confirmation on a single button of a form (data-confirm on the button)
document.addEventListener('click', function (e) {
  var b = e.target.closest && e.target.closest('button[data-confirm]');
  if (b && !window.confirm(b.getAttribute('data-confirm'))) e.preventDefault();
});
document.addEventListener('change', function (e) {
  if (e.target.getAttribute('data-autosubmit')) e.target.form.submit();
});
document.addEventListener('click', function (e) {
  if (e.target.classList.contains('copy') && navigator.clipboard) {
    navigator.clipboard.writeText(e.target.textContent);
    e.target.classList.add('copied');
    setTimeout(function () { e.target.classList.remove('copied'); }, 900);
  }
});

// Light/dark mode toggle (choice saved in this browser; default follows the system)
(function () {
  var btn = document.getElementById('theme-toggle');
  if (!btn) return;
  var root = document.documentElement;
  var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  function current() {
    var t = root.getAttribute('data-theme');
    if (t) return t;
    return media && media.matches ? 'dark' : 'light';
  }
  function label() {
    btn.textContent = current() === 'dark' ? '☀ Light mode' : '☾ Dark mode';
  }
  btn.addEventListener('click', function () {
    var next = current() === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('mailroom-theme', next); } catch (e) {}
    label();
  });
  if (media && media.addEventListener) media.addEventListener('change', label);
  label();
})();

// Copy buttons for file blocks (Relay server setup)
document.addEventListener('click', function (e) {
  var b = e.target.closest ? e.target.closest('.copybtn') : null;
  if (!b) return;
  var el = document.getElementById(b.getAttribute('data-copy'));
  if (!el) return;
  var done = function () { var t = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = t; }, 1200); };
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(el.textContent).then(done);
  } else {
    var r = document.createRange(); r.selectNodeContents(el);
    var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
    try { document.execCommand('copy'); done(); } catch (x) {}
  }
});

// Backup page: show the fields that belong to the chosen destination type
(function(){
  var t=document.getElementById('bk-type'); if(!t) return;
  var lbl={smb:'Share (//nas/share)',nfs:'NFS export (nas:/path)',local:'Folder on this server'};
  var ph={smb:'//nas.local/backup',nfs:'nas.local:/volume1/backup',local:'/srv/backup'};
  function upd(){
    var v=t.value;
    document.getElementById('bk-share-label').textContent=lbl[v];
    document.getElementById('bk-share').placeholder=ph[v];
    document.querySelectorAll('.bk-smb').forEach(function(e){e.style.display=v==='smb'?'':'none';});
    document.querySelectorAll('.bk-hint').forEach(function(e){e.style.display=e.dataset.type===v?'':'none';});
  }
  t.addEventListener('change',upd); upd();
})();

// Settings page, send connector 2: the server address is only needed for a fixed server
(function(){
  var m=document.getElementById('lan-mode'); if(!m) return;
  function upd(){
    var mx=m.value==='mx';
    document.querySelectorAll('.lan-host').forEach(function(e){e.style.visibility=mx?'hidden':'';});
    document.querySelectorAll('.lan-host input').forEach(function(e){e.required=!mx;});
    document.querySelectorAll('.lan-mx').forEach(function(e){e.style.display=mx?'':'none';});
  }
  m.addEventListener('change',upd); upd();
})();

// Mailbox page, forwarding: the address is only needed when forwarding is on
(function(){
  var m=document.getElementById('fwd-mode'); if(!m) return;
  function upd(){
    var on=m.value!=='local';
    document.querySelectorAll('.fwd-to').forEach(function(e){e.style.visibility=on?'':'hidden';});
    document.querySelectorAll('.fwd-to input').forEach(function(e){e.required=on;});
  }
  m.addEventListener('change',upd); upd();
})();

// Mailbox page: upload an Outlook .pst file in pieces, then start the import on the server
(function(){
  var f=document.getElementById('pstform'); if(!f) return;
  var msg=document.getElementById('pst-msg'), bar=document.getElementById('pst-bar'), btn=document.getElementById('pst-go');
  var csrf=f.querySelector('input[name=csrf]').value, busy=false;
  function mb(n){return (n/1048576).toFixed(n<10485760?1:0)+' MB';}
  function post(data){
    var fd=new FormData(); fd.append('csrf',csrf);
    Object.keys(data).forEach(function(k){fd.append(k,data[k]);});
    return fetch(location.pathname+'?p=mailbox',{method:'POST',body:fd,credentials:'same-origin'})
      .then(function(r){return r.json().catch(function(){throw new Error('server error ('+r.status+')');});});
  }
  function fail(e){ busy=false; btn.disabled=false; msg.textContent='Error: '+(e && e.message ? e.message : e); }
  window.addEventListener('beforeunload',function(e){ if(busy){ e.preventDefault(); e.returnValue=''; } });
  f.addEventListener('submit',function(ev){
    ev.preventDefault();
    var file=document.getElementById('pst-file').files[0];
    if(!file){ msg.textContent='Choose a .pst file first.'; return; }
    busy=true; btn.disabled=true; bar.hidden=false; bar.value=0; msg.textContent='Preparing…';
    var t0=Date.now();
    post({action:'pst_begin',username:f.dataset.username,name:file.name,size:file.size}).then(function(r){
      if(r.error) throw new Error(r.error);
      var id=r.id, size=r.chunk, off=0, tries=0;
      function next(){
        if(off>=file.size) return Promise.resolve();
        var piece=file.slice(off,off+size);
        return fetch(location.pathname+'?p=pst_chunk&id='+id+'&offset='+off,{method:'POST',body:piece,credentials:'same-origin',
            headers:{'X-CSRF':csrf,'Content-Type':'application/octet-stream'}})
          .then(function(res){return res.json().then(function(j){return {s:res.status,j:j};});})
          .then(function(x){
            if(x.s===200 || (x.s===409 && typeof x.j.size==='number')){ off=x.j.size; tries=0; }
            else throw new Error(x.j.error||('server error '+x.s));
            bar.value=Math.floor(off*100/file.size);
            var secs=(Date.now()-t0)/1000, rate=off/Math.max(secs,0.1);
            msg.textContent='Uploading '+mb(off)+' of '+mb(file.size)+' ('+bar.value+'%, '+mb(rate)+'/s) — keep this page open';
            return next();
          }, function(e){
            if(++tries<=5){ msg.textContent='Connection problem, retrying ('+tries+')…';
              return new Promise(function(ok){setTimeout(ok,3000*tries);}).then(function(){
                return fetch(location.pathname+'?p=pst_chunk&id='+id+'&offset=-1',{method:'POST',body:'',credentials:'same-origin',
                  headers:{'X-CSRF':csrf}}).then(function(r){return r.json();}).then(function(j){ if(typeof j.size==='number') off=j.size; return next(); });
              }); }
            throw e;
          });
      }
      return next().then(function(){
        msg.textContent='Upload complete, starting the import…';
        return post({action:'pst_start',id:id,mode:document.getElementById('pst-mode').value,
                     unread:document.getElementById('pst-unread').checked?'1':''});
      });
    }).then(function(r){
      if(r && r.error) throw new Error(r.error);
      busy=false; location.href=location.pathname+location.search+'#pst'; location.reload();
    }).catch(fail);
  });
})();
// reload the mailbox page while a PST import is running (not while the admin is uploading)
(function(){
  var b=document.getElementById('pst-busy'); if(!b) return;
  setTimeout(function(){
    var bar=document.getElementById('pst-bar');
    if(bar && !bar.hidden) return;
    location.reload();
  }, (parseInt(b.dataset.reload,10)||15)*1000);
})();

// Settings, blocked countries: filter the list while typing
(function(){
  var f=document.getElementById('geo-find'); if(!f) return;
  f.addEventListener('input',function(){
    var q=f.value.trim().toLowerCase();
    document.querySelectorAll('#geo-list label.check').forEach(function(l){
      l.hidden = q!=='' && l.dataset.n.indexOf(q)===-1 && !l.querySelector('input').checked;
    });
  });
})();
