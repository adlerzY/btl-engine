for (const root of document.querySelectorAll('.btl-catalog-group')) {
  const {schema,value,version,locked} = JSON.parse(root.dataset.config);
  const hidden = root.querySelector('input[type=hidden]');
  const rows = [];
  function button(label, fn) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button';
    button.textContent = label;
    button.onclick = fn;
    return button;
  }
  function field(parent, label, type, current, onChange) {
    const line = document.createElement('div');
    line.style.cssText = 'margin-bottom:8px;display:flex;align-items:center;gap:6px;flex-wrap:wrap';
    const wrap = document.createElement('label');
    wrap.style.flex = '1 1 190px';
    const input = document.createElement(type === 'html' ? 'textarea' : 'input');
    input.style.width = '100%';
    if (type === 'html') input.rows = 4;
    if (['url','media','link'].includes(type)) input.dir = 'ltr';
    const unsupported = current !== null && typeof current === 'object';
    input.disabled = locked || unsupported;
    input.value = unsupported ? 'ساختار قدیمی حفظ می‌شود' : current ?? '';
    input.oninput = () => onChange(input.value);
    wrap.append(label,input);
    line.append(wrap);
    if (!input.disabled && (type === 'media' || type === 'url')) {
      line.append(button('رسانه', () => {
        const picker = wp.media({title:'انتخاب تصویر',library:{type:'image'},multiple:false});
        picker.on('select', () => {
          const image = picker.state().get('selection').first().toJSON();
          input.value = type === 'media' ? image.id : image.url;
          onChange(input.value);
        });
        picker.open();
      }));
    }
    parent.append(line);
  }
  if (typeof schema === 'string') {
    field(root,'',schema,value,v => { hidden.value = JSON.stringify({version,value:v}); });
    continue;
  }
  const list = document.createElement('div');
  root.append(list);
  function sync() {
    hidden.value = JSON.stringify({version,rows});
  }
  function append(source, data) {
    const entry = {source,changes:{}};
    rows.push(entry);
    const card = document.createElement('div');
    card.style.cssText = 'border:1px solid #ccd0d4;padding:12px;margin:10px 0';
    for (const [key,[label,type]] of Object.entries(schema)) {
      field(card,label,type,data[key],v => {entry.changes[key]=v; sync();});
    }
    if (!locked) {
      card.append(button('بالا', () => {
        const i = rows.indexOf(entry);
        if (!i) return;
        [rows[i-1],rows[i]] = [rows[i],rows[i-1]];
        list.insertBefore(card,card.previousElementSibling);
        sync();
      }),button('حذف ردیف', () => {
        if (source !== null && !window.confirm('این ردیف با ذخیره فرم حذف شود؟')) return;
        rows.splice(rows.indexOf(entry),1);
        card.remove();
        sync();
      }));
    }
    list.append(card);
  }
  for (const [key,row] of Object.entries(value)) append(key,row);
  if (!locked) root.append(button('افزودن ردیف', () => append(null,{})));
  else if (!rows.length) root.append('بدون ردیف');
}
