(function(){
  function qs(sel, root){ return (root||document).querySelector(sel); }
  function qsa(sel, root){ return Array.prototype.slice.call((root||document).querySelectorAll(sel)); }
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, c=>({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","'":"&#39;"}[c])); }
  function fmtPrice(p){
    if(p==null||p==='') return '';
    var s = String(p).replace(/\s+/g,'').replace(',', '.').trim();
    var n = Number(s);
    if(!isFinite(n)) return String(p).trim() + ' ₽';
    var parts = n.toFixed(2).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return parts[0] + ',' + parts[1] + ' ₽';
  }
  function norm(s){ return String(s||'').toLowerCase().replace(/ё/g,'е').replace(/[^a-zа-я0-9]+/g,' ').trim(); }

  async function loadJSON(url){
    const r = await fetch(url, {cache:'no-cache'});
    if(!r.ok) throw new Error('HTTP '+r.status);
    return r.json();
  }

  function resolvePhotoSrc(photo, base){
    photo = String(photo || '').trim();
    if(!photo) return '';
    if(/^https?:\/\//i.test(photo)) return photo;
    var siteRootPrefix = '../' + (base || ''); // base is relative to catalog root; catalog root is one level below site root
    return siteRootPrefix + photo.replace(/^\/+/, '');
  }

  function cardHTML(p, base){
    base = base || '';
    const href = base + 'p/' + encodeURIComponent(p.s || p.slug) + '/';
    const img = resolvePhotoSrc(p.ph || p.photo || '', base);
    const price = p.p || p.price || '';
    return '<article class="card">'+
      '<a class="card-img" href="'+esc(href)+'">'+(img?'<img loading="lazy" src="'+esc(img)+'" alt="'+esc(p.t||p.title)+'">':'<div class="ph">Нет фото</div>')+'</a>'+
      '<div class="card-body">'+
        '<div class="card-cat">'+esc(p.c||p.category||'')+'</div>'+
        '<div class="card-title"><a href="'+esc(href)+'">'+esc(p.t||p.title)+'</a></div>'+
        (p.b||p.brand?'<div class="card-brand">'+esc(p.b||p.brand)+'</div>':'')+
        '<div class="price-row">'+(price?'<span class="price">'+esc(fmtPrice(price))+'</span>':'<span class="price" style="color:#6b7280;font-weight:500">Цена по запросу</span>')+'</div>'+
      '</div>'+
    '</article>';
  }

  function renderGrid(items, root, base, limit){
    const el = typeof root==='string'?qs(root):root; if(!el) return;
    const list = (limit?items.slice(0,limit):items);
    if(!list.length){ el.innerHTML = '<div class="empty">Ничего не найдено</div>'; return; }
    el.innerHTML = list.map(p=>cardHTML(p, base)).join('');
  }

  async function initSearch(opts){
    opts = opts||{};
    const input = qs(opts.input||'#catalog-search');
    const results = qs(opts.results||'#catalog-results');
    const meta = qs(opts.meta||'#catalog-meta');
    if(!input || !results) return;
    const base = opts.base || '';
    let index = [];
    try { index = await loadJSON(opts.dataUrl || (base + 'data/search.json')); } catch(e){ results.innerHTML='<div class="empty">Не удалось загрузить каталог</div>'; return; }
    const category = opts.category || '';
    const baseList = category ? index.filter(x=>x.c===category || x.cs===category) : index;
    function run(){
      const q = norm(input.value);
      let list = baseList;
      if(q){
        const terms = q.split(' ').filter(Boolean);
        list = baseList.filter(x=>{
          const hay = norm((x.t||'')+' '+(x.b||'')+' '+(x.c||''));
          return terms.every(t=>hay.indexOf(t)!==-1);
        });
      }
      renderGrid(list, results, base, opts.limit || 60);
      if(meta) meta.textContent = 'Найдено: ' + list.length + (q? ' по запросу «'+input.value+'»':'' );
    }
    input.addEventListener('input', run);
    run();
    return {index, run};
  }

  async function initPopular(opts){
    opts=opts||{};
    const root = qs(opts.root||'#popular-root'); if(!root) return;
    const base = opts.base || '';
    try{
      const items = await loadJSON(opts.dataUrl || (base + 'data/popular.json'));
      renderGrid(items, root, base, opts.limit || 12);
    }catch(e){ root.innerHTML='<div class="empty">Не удалось загрузить популярные товары</div>'; }
  }

  function initStickyCompact(){
    const sticky = qs('.layout > main .catalog-sticky');
    if(!sticky) return;
    let lastY = window.scrollY || 0;
    function onScroll(){
      const y = window.scrollY || 0;
      const desktop = window.innerWidth >= 901;
      if(!desktop){ sticky.classList.remove('is-compact'); lastY = y; return; }
      if(y > 140 && y >= lastY) sticky.classList.add('is-compact');
      else if(y < 80) sticky.classList.remove('is-compact');
      lastY = y;
    }
    window.addEventListener('scroll', onScroll, {passive:true});
    window.addEventListener('resize', onScroll);
    onScroll();
  }

  // ---------- Запрос предложения: выбранные товары в localStorage ----------
  var INQ_KEY = 'damir-inquiry-v1';

  function inqLoad(){
    try {
      var a = JSON.parse(localStorage.getItem(INQ_KEY) || '[]');
      return Array.isArray(a) ? a.filter(function(x){ return x && x.s && x.t; }) : [];
    } catch(e){ return []; }
  }
  function inqSave(list){
    try { localStorage.setItem(INQ_KEY, JSON.stringify(list)); } catch(e){}
  }
  function inqIndex(list, slug){
    for(var i=0; i<list.length; i++){ if(list[i].s === slug) return i; }
    return -1;
  }
  function inqPlural(n){
    var n10 = n % 10, n100 = n % 100;
    if(n10 === 1 && n100 !== 11) return n + ' позиция';
    if(n10 >= 2 && n10 <= 4 && (n100 < 12 || n100 > 14)) return n + ' позиции';
    return n + ' позиций';
  }
  function inqRefreshBadges(bump){
    var n = inqLoad().length;
    qsa('[data-inquiry-count]').forEach(function(el){
      el.textContent = String(n);
      el.hidden = n === 0;
      var host = el.closest ? el.closest('.header-inquiry') : el.parentNode;
      if(host){
        host.classList.toggle('has-items', n > 0);
        host.setAttribute('title', n > 0 ? 'Запрос предложения: ' + inqPlural(n) : 'Запрос предложения');
      }
      if(bump){
        if(host){ host.classList.remove('is-bump'); void host.offsetWidth; host.classList.add('is-bump'); }
        el.classList.remove('is-bump'); void el.offsetWidth; el.classList.add('is-bump');
      }
    });
  }
  function inqSetupBox(box){
    var slug = box.getAttribute('data-slug') || '';
    var openBtn = box.querySelector('[data-inquiry-open]');
    var panel = box.querySelector('[data-inquiry-panel]');
    var qty = box.querySelector('[data-inquiry-qty]');
    var hint = box.querySelector('[data-inquiry-hint]');
    var hintDefault = hint ? hint.textContent : '';
    var addBtn = box.querySelector('[data-inquiry-add]');
    var removeBtn = box.querySelector('[data-inquiry-remove]');
    var done = box.querySelector('[data-inquiry-done]');
    var doneQty = box.querySelector('[data-inquiry-done-qty]');
    if(!openBtn || !panel || !qty) return;

    function currentItem(){
      var list = inqLoad();
      var i = inqIndex(list, slug);
      return i >= 0 ? list[i] : null;
    }
    function sync(){
      var item = currentItem();
      openBtn.textContent = item ? 'В запросе ✓' : 'Запросить предложение';
      openBtn.classList.toggle('is-added', !!item);
      openBtn.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
      if(addBtn) addBtn.textContent = item ? 'Обновить количество' : 'Добавить в запрос';
      if(removeBtn) removeBtn.hidden = !item;
      if(done) done.hidden = !item;
      if(item && doneQty) doneQty.textContent = item.q ? (item.q + ' шт') : 'количество уточним в письме';
      if(item && document.activeElement !== qty) qty.value = item.q || '';
      if(!item && document.activeElement !== qty) qty.value = '';
    }
    function setError(msg){
      if(!hint) return;
      hint.textContent = msg || hintDefault;
      hint.classList.toggle('is-error', !!msg);
    }

    openBtn.addEventListener('click', function(){
      panel.hidden = !panel.hidden;
      openBtn.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
      if(!panel.hidden){
        sync();
        setError('');
        try { qty.focus(); } catch(e){}
        if(panel.getBoundingClientRect && panel.getBoundingClientRect().bottom > window.innerHeight){
          panel.scrollIntoView({block:'nearest'});
        }
      }
    });

    panel.addEventListener('submit', function(e){
      e.preventDefault();
      var n = parseInt(qty.value, 10);
      if(!n || n < 1){
        setError('Укажите количество — целое число от 1.');
        try { qty.focus(); } catch(err){}
        return;
      }
      var list = inqLoad();
      var i = inqIndex(list, slug);
      var item = {
        s: slug,
        t: box.getAttribute('data-title') || '',
        b: box.getAttribute('data-brand') || '',
        sku: box.getAttribute('data-sku') || '',
        q: n
      };
      if(i >= 0) list[i] = item; else list.push(item);
      inqSave(list);
      setError('');
      sync();
      inqRefreshBadges(true);
      if(window.ym){ try { ym(112379313, 'reachGoal', 'inquiry_add'); } catch(err){} }
    });

    if(removeBtn){
      removeBtn.addEventListener('click', function(){
        var list = inqLoad().filter(function(x){ return x.s !== slug; });
        inqSave(list);
        panel.hidden = true;
        sync();
        inqRefreshBadges(true);
      });
    }

    box.addEventListener('inquiry:sync', sync);
    sync();
  }
  function initInquiry(){
    qsa('[data-inquiry-box]').forEach(inqSetupBox);
    inqRefreshBadges(false);
    window.addEventListener('storage', function(e){
      if(e.key === INQ_KEY){ inqRefreshBadges(false); qsa('[data-inquiry-box]').forEach(function(box){ var btn = box.querySelector('[data-inquiry-open]'); if(btn) btn.dispatchEvent(new CustomEvent('inquiry:sync')); }); }
    });
  }
  window.DamirInquiry = { load: inqLoad, save: inqSave, count: function(){ return inqLoad().length; }, refresh: inqRefreshBadges };

  function initAll(){ initStickyCompact(); initInquiry(); }
  if(document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAll);
  else initAll();

  window.DamirCatalog = { initSearch, initPopular, renderGrid, loadJSON, esc };
})();