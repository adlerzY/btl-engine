(() => {
  const root = document.getElementById('btl-fields-editor');
  if (!root) return;
  const { fields, children, library, canShare, version } = JSON.parse(root.dataset.config);
  const payload = document.getElementById('btl-fields-payload');
  const shared = new Set();
  const types = { digits: 'شناسه عددی', text: 'متن', select: 'انتخاب از فهرست' };
  const make = (tag, text = '') => {
    const el = document.createElement(tag);
    el.textContent = text;
    return el;
  };
  function button(label, fn) {
    const el = make('button', label);
    el.type = 'button';
    el.className = 'button';
    el.onclick = fn;
    return el;
  }
  function select(items, onChange) {
    const el = make('select');
    for (const [value, label] of items) el.add(new Option(label, value));
    el.onchange = onChange;
    return el;
  }
  function group() {
    const el = make('div');
    el.style.cssText = 'display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:10px 0';
    return el;
  }
  const method = select([['direct','مستقیم'],['gift','گیفت']], render);
  const scope = select([[0,'همه متغیرها'], ...children.map(id => [id, 'متغیر #' + id])], render);
  const presets = select([['','انتخاب از کتابخانه'], ...library.map((f,i) =>
    [i, f.label + ' · ' + types[f.type] + ' · ' + (f.hint || f.id).slice(0,32)])]);
  const toolbar = group(), list = make('div'), preview = make('div');
  toolbar.append('روش',method,'دامنه',scope);
  function add(item) {
    if (fields.some(f => f.method === method.value && f.variation === +scope.value && f.id === item.id)) {
      window.alert('این فیلد قبلاً اضافه شده است.');
      return;
    }
    fields.push({...item, method:method.value, variation:+scope.value});
    update();
  }
  const actions = group();
  actions.append(button('＋ فیلد محلی', () => add({
    id:'f_' + crypto.getRandomValues(new Uint32Array(2)).join('_'),
    type:'digits', label:'UID', hint:'', required:true, min:1, max:64, options:[]
  })), presets, button('افزودن از کتابخانه', () => {
    if (presets.value !== '') add(library[+presets.value]);
  }));
  const orphaned = fields.filter(f => f.variation && !children.includes(f.variation));
  if (orphaned.length) {
    const warning = group();
    warning.append('بعضی متغیرها دیگر در این محصول نیستند. پیش از ذخیره، تعریف‌های مربوط به آن‌ها را حذف کنید.',
      button('حذف تعریف‌های بدون متغیر (' + orphaned.length + ')', () => {
        for (const f of orphaned) fields.splice(fields.indexOf(f), 1);
        warning.remove();
        update();
      }));
    root.append(warning);
  }
  root.append(toolbar,list,actions,make('hr'),make('strong','پیش‌نمایش فیلدهای طراحی‌شده'),preview);
  function visible() {
    const rows = new Map();
    for (const variation of new Set([0,+scope.value])) {
      for (const f of fields) if (f.method === method.value && f.variation === variation) rows.set(f.id,f);
    }
    return [...rows.values()];
  }
  function drawPreview() {
    preview.replaceChildren();
    for (const f of visible()) {
      const row = group();
      const input = f.type === 'select' ? select([['','انتخاب کنید'], ...f.options.map(x => [x,x])]) : make('input');
      input.disabled = true;
      input.placeholder = f.type === 'digits' ? '۰۱۲۳۴۵' : 'متن';
      row.append(make('strong', f.label + (f.required ? ' *' : '')), input, make('small',f.hint));
      preview.append(row);
    }
    if (!preview.childElementCount) preview.textContent = 'هنوز فیلدی تعریف نشده است.';
  }
  function update(redraw = true) {
    payload.value = JSON.stringify({version,fields,share:fields.flatMap((f,i) => shared.has(f) ? [i] : [])});
    if (redraw) render(); else drawPreview();
  }
  function render() {
    list.replaceChildren();
    for (const f of visible()) {
      const box = make('div');
      box.style.cssText = 'background:#f6f7f7;padding:8px 12px;margin:8px 0;border-inline-start:3px solid #2271b1';
      list.append(box);
      const row = group();
      box.append(row);
      if (f.variation !== +scope.value) {
        row.append(make('strong', f.label), 'از تنظیمات محصول', button('شخصی‌سازی',()=>add(f)));
        continue;
      }
      function control(label, key, kind = 'text') {
        const wrap = make('label',label + ' ');
        const input = make('input');
        input.type = kind;
        if (kind === 'checkbox') input.checked = key === 'share' ? shared.has(f) : f[key];
        else {
          input.value = key === 'options' ? f.options.join('، ') : f[key];
          input.maxLength = key === 'hint' ? 180 : key === 'label' ? 60 : 2500;
          if (kind === 'number') input.style.width = '68px';
          if (key === 'options') input.style.width = '280px';
        }
        input.oninput = () => {
          if (key === 'share') input.checked ? shared.add(f) : shared.delete(f);
          else if (key === 'options') f.options = input.value.split(/[،,]/).map(s=>s.trim()).filter(Boolean);
          else f[key] = kind === 'checkbox' ? input.checked : kind === 'number' ? +input.value : input.value;
          update(false);
        };
        wrap.append(input);
        return wrap;
      }
      const type = select(Object.entries(types), () => { f.type = type.value; update(); });
      type.value = f.type;
      row.append(control('عنوان','label'),type,control('الزامی','required','checkbox'));
      const detail = group();
      detail.append(control('راهنما','hint'));
      if (f.type === 'select') detail.append(control('گزینه‌ها با ویرگول','options'));
      else detail.append(control('حداقل طول','min','number'),control('حداکثر طول','max','number'));
      box.append(detail);
      const footer = group();
      if (canShare) footer.append(control('ذخیره یک نسخه در کتابخانه','share','checkbox'));
      const override = f.variation && fields.some(x=>!x.variation && x.method === f.method && x.id === f.id);
      footer.append(button(override ? 'بازگشت به پیش‌فرض محصول' : 'حذف فیلد', () => {
        fields.splice(fields.indexOf(f),1);
        shared.delete(f);
        update();
      }));
      box.append(footer);
    }
    drawPreview();
  }
  render();
})();
