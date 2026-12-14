@if (config('marketing.enabled') && !auth()->user()?->isStaff() && !auth()->user()?->isCourier())
<script>
    /* No marketing storage before opt-in. For a first landing, capture only
       the existing ID fields on consent, never the full URL or contact data. */
    window.addEventListener('consent:all', function () {
        const url = new URLSearchParams(window.location.search);
        const fields = ['utm_source','utm_medium','utm_id','utm_content','utm_term'];
        if (!['utm_id','utm_content','utm_term'].every(k => url.has(k))) return;
        const payload = {};
        fields.forEach(k => { if (url.has(k)) payload[k] = url.get(k); });
        fetch(@json(route('marketing.consent')), {
            method:'POST', credentials:'same-origin',
            headers:{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
            body:JSON.stringify(payload),keepalive:true
        }).catch(() => {});
    });
</script>
@endif
