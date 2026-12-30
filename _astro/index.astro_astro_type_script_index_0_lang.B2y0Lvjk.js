function ge(){const j=document.getElementById("insights-hero"),N=document.getElementById("insights-index-view"),P=document.getElementById("article-fullpage-view"),S=document.getElementById("article-fullpage-content"),W=Array.from(document.querySelectorAll("[data-audience-tab]")),Y=Array.from(document.querySelectorAll("[data-category-tab]")),h=document.getElementById("insights-search"),g=document.getElementById("insights-search-clear"),D=document.getElementById("insights-tag-ribbon-wrap"),Z=document.getElementById("insights-tag-ribbon"),L=document.getElementById("insights-results-bar"),X=document.getElementById("insights-results-text"),G=document.getElementById("insights-active-filters"),R=document.getElementById("insights-clear-filters"),B=document.getElementById("insights-skeleton"),y=document.getElementById("insights-grid"),$=document.getElementById("insights-empty"),ee=document.getElementById("insights-empty-title"),te=document.getElementById("insights-empty-body"),A=document.getElementById("insights-empty-reset"),v=document.getElementById("insights-pagination"),x=document.getElementById("article-quickread-modal"),se=document.getElementById("qr-header-badges"),H=document.getElementById("qr-modal-body"),T=document.getElementById("qr-launch-full-top"),E=document.getElementById("qr-launch-full-bottom"),U=document.getElementById("qr-audience-cta"),xe=document.getElementById("qr-copy-link"),me=document.title,s={audience:"All",category:"All",tag:"",q:"",page:1,perPage:9,articleSlug:"",postsBySlug:new Map,activeModalSlug:"",tagLabelsBySlug:new Map},a=e=>String(e??"").replace(/[&<>"']/g,t=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[t]??t),F=e=>{const t=String(e??"").trim();return/^\/api\/cms-media\.php\?f=[a-f0-9]{32}\.(jpg|jpeg|png|webp)$/.test(t)?t:""},O=e=>{if(!e)return"";const t=e.slice(0,10),n=new Date(`${t}T00:00:00Z`);return Number.isNaN(n.getTime())?t:new Intl.DateTimeFormat("en-US",{month:"short",day:"numeric",year:"numeric",timeZone:"UTC"}).format(n)},_=e=>{switch(e){case"Compliance":return"bg-emerald-50 text-emeraldLive border border-emerald-200";case"Regulation":return"bg-sssiRedTint text-sssiRed border border-sssiRedBorder";case"Story":return"bg-amber-50 text-amber-800 border border-amber-200";case"Update":return"bg-slate-100 text-ink border border-slate-300";default:return"bg-stone text-ink border border-hairline"}},K=e=>e==="All"?"bg-emerald-50 text-emeraldLive border border-emerald-200":e==="Principals"?"bg-sssiRedTint text-sssiRed border border-sssiRedBorder":"bg-stone text-ink border border-hairline",z=e=>e==="All"?"All Audiences":`For ${e}`,be=e=>e==="All"?{href:"/about/",label:"About Sea Sunshine"}:e==="Principals"?{href:"/principals/crew-matrix/",label:"Request Crew Matrix"}:{href:"/seafarers/apply/",label:"Apply in 2 Minutes"},fe=e=>{const t=String(e||"").trim();return!t||/^(javascript|data|vbscript):/i.test(t)?"":/^https?:\/\//i.test(t)?t:/^(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:[\/?#].*)?$/i.test(t)?`https://${t}`:""},ne=e=>{const t=fe(e);if(!t)return"";try{const n=new URL(t);if(n.protocol!=="http:"&&n.protocol!=="https:")return"";const i=n.hostname.replace(/^www\./,"")||"Original Source";return`
          <div class="mt-7 p-4 sm:p-5 rounded-2xl bg-offwhite border border-hairline border-l-4 border-l-sssiRed flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="min-w-0">
              <div class="font-mono text-[10px] font-bold uppercase tracking-widest text-sssiRed">
                Resource Link &bull; Original Source
              </div>
              <p class="text-xs text-muted mt-1">
                Reference source where this article was taken from
              </p>
              <a
                href="${a(n.href)}"
                target="_blank"
                rel="noopener noreferrer"
                class="mt-1.5 inline-flex items-center gap-1.5 font-mono text-[11px] font-semibold text-ink hover:text-sssiRed transition-colors break-all"
              >
                <span class="underline underline-offset-2 decoration-hairline hover:decoration-sssiRed">${a(i)}</span>
                <span class="text-subtle font-normal truncate max-w-[260px] sm:max-w-[380px]">${a(n.pathname!=="/"?n.pathname+n.search:"")}</span>
              </a>
            </div>
            <a
              href="${a(n.href)}"
              target="_blank"
              rel="noopener noreferrer"
              class="shrink-0 min-h-[40px] px-4 py-2 rounded-xl bg-white hover:bg-sssiRed border border-hairline hover:border-sssiRed text-ink hover:text-white font-semibold text-xs inline-flex items-center justify-center gap-1.5 transition-all shadow-2xs"
            >
              <span>Open Resource</span>
              <span aria-hidden="true">&nearr;</span>
            </a>
          </div>
        `}catch{return""}},ie=e=>{const t=`${window.location.origin}/insights/?article=${encodeURIComponent(e)}`,n=window;typeof n.sssiCopyText=="function"?n.sssiCopyText(t,"Article Link"):navigator.clipboard?.writeText&&(navigator.clipboard.writeText(t).catch(()=>{}),n.sssiShowToast?.("Copied Article Link"))},V=e=>{const t=document.getElementById("dynamic-article-jsonld");if(t&&t.remove(),!e)return;const n=document.createElement("script");n.type="application/ld+json",n.id="dynamic-article-jsonld",n.textContent=JSON.stringify({"@context":"https://schema.org","@type":"Article",headline:e.title,description:e.metaDescription||e.summary||e.excerpt||"",datePublished:e.publishedAt||e.badgeDate||void 0,author:{"@type":"Organization",name:e.authorName||"Sea Sunshine Shipping, Inc."},publisher:{"@type":"Organization",name:"Sea Sunshine Shipping, Inc.",url:window.location.origin},mainEntityOfPage:`${window.location.origin}/insights/?article=${encodeURIComponent(e.slug)}`,keywords:(e.tags||[]).map(i=>i.label).join(", ")||void 0}),document.head.appendChild(n)},b=(e=!1)=>{const t=new URLSearchParams;s.articleSlug?t.set("article",s.articleSlug):(s.audience!=="All"&&t.set("audience",s.audience),s.category!=="All"&&t.set("category",s.category),s.tag&&t.set("tag",s.tag),s.q&&t.set("q",s.q),s.page>1&&t.set("page",String(s.page)));const n=t.toString(),i=n?`/insights/?${n}`:"/insights/";e?window.history.replaceState({},"",i):window.history.pushState({},"",i)},re=()=>{const e=new URLSearchParams(window.location.search);s.articleSlug=(e.get("article")||"").trim(),s.audience=["All","Principals","Seafarers"].includes(e.get("audience")||"")?String(e.get("audience")):"All",s.category=["All","News","Update","Compliance","Regulation","Story"].includes(e.get("category")||"")?String(e.get("category")):"All",s.tag=(e.get("tag")||"").trim().toLowerCase(),s.q=(e.get("q")||"").trim(),s.page=Math.max(1,parseInt(e.get("page")||"1",10)||1),h&&(h.value=s.q),g&&(g.classList.toggle("hidden",!s.q),g.classList.toggle("inline-flex",!!s.q))},ae=e=>{W.forEach(t=>{const n=t.dataset.audienceTab||"All",i=n===s.audience;t.setAttribute("aria-selected",String(i)),t.classList.toggle("bg-white",i),t.classList.toggle("text-sssiRed",i),t.classList.toggle("shadow-2xs",i),t.classList.toggle("text-muted",!i),e&&(n==="All"&&(t.textContent=e.all?`All (${e.all})`:"All"),n==="Principals"&&(t.textContent=e.principals?`Principals (${e.principals})`:"Principals"),n==="Seafarers"&&(t.textContent=e.seafarers?`Seafarers (${e.seafarers})`:"Seafarers"))}),Y.forEach(t=>{const n=t.dataset.categoryTab||"All",i=n===s.category;if(t.setAttribute("aria-pressed",String(i)),t.className=i?"min-h-[36px] px-3.5 py-1.5 rounded-xl text-xs font-semibold border transition-all cursor-pointer bg-sssiRedTint text-sssiRed border-sssiRedBorder":"min-h-[36px] px-3.5 py-1.5 rounded-xl text-xs font-semibold border transition-all cursor-pointer bg-offwhite text-muted border-hairline hover:text-ink hover:bg-stone",e&&n!=="All"&&e.categories){const r=e.categories[n]??0;t.textContent=r>0?`${n} (${r})`:n}})},he=e=>{if(!(!D||!Z)){if(e.forEach(t=>s.tagLabelsBySlug.set(t.slug,t.label)),e.length===0){D.classList.add("hidden");return}D.classList.remove("hidden"),Z.innerHTML=e.slice(0,14).map(t=>{const i=s.tag===t.slug?"bg-sssiRed text-white border-sssiRed":"bg-offwhite text-ink border-hairline hover:border-sssiRedBorder hover:text-sssiRed";return`<button type="button" data-filter-tag="${a(t.slug)}" class="px-2.5 py-1 rounded-full border font-mono text-[10px] font-semibold transition-colors cursor-pointer ${i}">#${a(t.label)}${t.count?` <span class="opacity-70">${t.count}</span>`:""}</button>`}).join("")}},oe=(e,t=!1)=>{const n=e.category||"News",i=e.audience||"All",r=e.circularCode||e.refCode||"",l=F(e.coverImageUrl),c=e.excerpt||e.summary||"",p=e.readingTimeMin||1,d=O(e.badgeDate||e.publishedAt),o=Array.isArray(e.tags)?e.tags:[],u=o.slice(0,t?2:4),q=o.length-u.length;return`
        <article class="bg-white rounded-2xl border border-hairline ${e.isFeatured?"border-t-2 border-t-sssiRed":""} overflow-hidden shadow-2xs hover:shadow-md hover:border-sssiRedBorder transition-all flex flex-col">
          ${l?`
            <button type="button" data-open-quickread="${a(e.slug)}" class="block w-full aspect-[16/9] overflow-hidden bg-stone cursor-pointer text-left">
              <img src="${a(l)}" alt="${a(e.coverImageAlt||e.title)}" loading="lazy" decoding="async" class="w-full h-full object-cover hover:scale-[1.02] transition-transform duration-300" />
            </button>
          `:""}
          <div class="p-5 sm:p-6 flex flex-col flex-1 justify-between">
            <div>
              <div class="flex flex-wrap items-center gap-1.5 mb-3">
                <span class="font-mono text-[10px] font-bold px-2 py-0.5 rounded ${_(n)}">${a(n)}</span>
                <span class="font-mono text-[10px] font-bold px-2 py-0.5 rounded ${K(i)}">${a(z(i))}</span>
                ${e.isFeatured?'<span class="font-mono text-[10px] font-bold px-2 py-0.5 rounded bg-sssiRed text-white">Featured</span>':""}
              </div>
              <div class="font-mono text-[10px] text-subtle mb-2 flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                ${r?`<span>${a(r)}</span><span aria-hidden="true">&bull;</span>`:""}
                ${d?`<span>${a(d)}</span><span aria-hidden="true">&bull;</span>`:""}
                <span>${p} min read</span>
              </div>
              <h2 class="font-display font-bold text-lg text-ink leading-snug line-clamp-2">
                <button type="button" data-open-quickread="${a(e.slug)}" class="text-left hover:text-sssiRed transition-colors cursor-pointer">
                  ${a(e.title)}
                </button>
              </h2>
              ${c?`<p class="text-xs sm:text-[13px] text-muted mt-2.5 leading-relaxed line-clamp-3">${a(c)}</p>`:""}
              ${u.length>0?`
                <div class="mt-3.5 flex flex-wrap items-center gap-1.5">
                  ${u.map(w=>`<button type="button" data-filter-tag="${a(w.slug)}" class="px-2 py-0.5 rounded-full bg-stone hover:bg-sssiRedTint border border-hairline hover:border-sssiRedBorder font-mono text-[10px] font-medium text-muted hover:text-sssiRed transition-colors cursor-pointer">#${a(w.label)}</button>`).join("")}
                  ${q>0?`<span class="font-mono text-[10px] text-subtle">+${q}</span>`:""}
                </div>
              `:""}
            </div>

            <div class="mt-5 pt-3.5 border-t border-hairline flex items-center justify-between gap-2">
              <button
                type="button"
                data-open-quickread="${a(e.slug)}"
                class="min-h-[36px] px-3.5 py-1.5 rounded-xl bg-sssiRed hover:bg-sssiRedHover text-white font-semibold text-xs inline-flex items-center gap-1.5 transition-colors cursor-pointer"
              >
                <span>Read More</span>
                <span aria-hidden="true">&rarr;</span>
              </button>
              <a
                href="/insights/?article=${encodeURIComponent(e.slug)}"
                data-open-fullpage="${a(e.slug)}"
                class="min-h-[36px] px-2.5 py-1.5 rounded-lg text-xs font-semibold text-muted hover:text-sssiRed hover:bg-offwhite inline-flex items-center gap-1 transition-colors"
              >
                <span>Full Page</span>
                <span aria-hidden="true">&nearr;</span>
              </a>
            </div>
          </div>
        </article>
      `},le=(e,t)=>{if(!v)return;if(t<=1){v.classList.add("hidden"),v.classList.remove("flex"),v.innerHTML="";return}v.classList.remove("hidden"),v.classList.add("flex");const n=[];n.push(`<button type="button" data-page="${e-1}" ${e<=1?"disabled":""} class="min-h-[40px] px-3.5 py-2 rounded-xl border border-hairline bg-white text-xs font-semibold text-ink hover:bg-stone disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">&larr; Previous</button>`);for(let i=1;i<=t;i++){if(t>7&&i!==1&&i!==t&&Math.abs(i-e)>1){(i===2||i===t-1)&&n.push('<span class="px-1 font-mono text-xs text-subtle">&hellip;</span>');continue}const r=i===e;n.push(`<button type="button" data-page="${i}" aria-current="${r?"page":"false"}" class="min-w-[40px] min-h-[40px] px-3 py-2 rounded-xl border text-xs font-mono font-bold transition-colors cursor-pointer ${r?"bg-sssiRed text-white border-sssiRed":"bg-white text-ink border-hairline hover:bg-stone"}">${i}</button>`)}n.push(`<button type="button" data-page="${e+1}" ${e>=t?"disabled":""} class="min-h-[40px] px-3.5 py-2 rounded-xl border border-hairline bg-white text-xs font-semibold text-ink hover:bg-stone disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer">Next &rarr;</button>`),v.innerHTML=n.join("")},I=(e=!1)=>{s.articleSlug="",document.title=me,V(null),j?.classList.remove("hidden"),N?.classList.remove("hidden"),P?.classList.add("hidden"),b(!0),e||m()},m=async()=>{if(!y||!B||!$)return;ae(),B.classList.remove("hidden"),y.classList.add("hidden"),$.classList.add("hidden");const e=new URLSearchParams({page:String(s.page),per_page:String(s.perPage)});s.audience!=="All"&&e.set("audience",s.audience),s.category!=="All"&&e.set("category",s.category),s.tag&&e.set("tag",s.tag),s.q&&e.set("q",s.q);try{const t=await fetch(`/api/insights.php?${e.toString()}`,{headers:{Accept:"application/json"}}),n=t.ok?await t.json().catch(()=>null):null;if(B.classList.add("hidden"),!n?.ok||!Array.isArray(n.posts)){$.classList.remove("hidden");return}ae(n.counts),he(Array.isArray(n.tags)?n.tags:[]);const i=s.audience!=="All"||s.category!=="All"||!!s.tag||!!s.q,r=Number(n.total??n.posts.length),l=Number(n.page??1),c=Number(n.perPage??s.perPage),p=Number(n.totalPages??1);if(s.page=l,L&&X&&G&&R)if(r>0||i){L.classList.remove("hidden"),L.classList.add("flex");const d=r>0?(l-1)*c+1:0,o=Math.min(r,l*c);X.textContent=r>0?`Showing ${d}–${o} of ${r} ${r===1?"article":"articles"}`:"0 matching articles";const u=[];s.category!=="All"&&u.push(`<span class="px-2 py-0.5 rounded bg-sssiRedTint border border-sssiRedBorder font-mono text-[10px] font-bold text-sssiRed">${a(s.category)}</span>`),s.tag&&u.push(`<span class="px-2 py-0.5 rounded bg-ink text-white font-mono text-[10px] font-bold">#${a(s.tagLabelsBySlug.get(s.tag)||s.tag)}</span>`),s.q&&u.push(`<span class="px-2 py-0.5 rounded bg-stone border border-hairline font-mono text-[10px] font-semibold text-ink">&ldquo;${a(s.q)}&rdquo;</span>`),G.innerHTML=u.join(""),R.classList.toggle("hidden",!i),R.classList.toggle("inline-flex",i)}else L.classList.add("hidden");if(n.posts.length===0){y.innerHTML="",y.classList.add("hidden"),$.classList.remove("hidden"),ee&&(ee.textContent=i?"No articles match these filters.":"No published articles yet."),te&&(te.textContent=i?"Try clearing a keyword tag, switching categories, or searching with a broader term.":"New company announcements, fleet updates, MARINA & DMW regulations, compliance briefs, and stories from our Manila editorial desk will appear here."),A&&(A.classList.toggle("hidden",!i),A.classList.toggle("inline-flex",i)),le(1,1);return}n.posts.forEach(d=>s.postsBySlug.set(d.slug,d)),y.innerHTML=n.posts.map(d=>oe(d)).join(""),y.classList.remove("hidden"),$.classList.add("hidden"),le(l,p)}catch{B.classList.add("hidden"),$.classList.remove("hidden")}},de=e=>{if(!x||!se||!H)return;s.activeModalSlug=e.slug;const t=e.category||"News",n=e.audience||"All",i=e.circularCode||e.refCode||"",r=`/insights/?article=${encodeURIComponent(e.slug)}`,l=F(e.coverImageUrl),c=be(n);se.innerHTML=`
        <span class="font-mono text-[10px] font-bold px-2 py-0.5 rounded ${_(t)}">${a(t)}</span>
        <span class="font-mono text-[10px] font-bold px-2 py-0.5 rounded ${K(n)}">${a(z(n))}</span>
        ${i?`<span class="font-mono text-[10px] text-subtle">${a(i)}</span>`:""}
        <span class="font-mono text-[10px] text-subtle">&bull; ${e.readingTimeMin||1} min read</span>
      `,T&&(T.href=r),E&&(E.href=r),U&&(U.href=c.href,U.innerHTML=`<span>${a(c.label)}</span>`);const p=(e.tags||[]).map(d=>`<button type="button" data-modal-tag="${a(d.slug)}" class="px-2.5 py-1 rounded-full bg-stone hover:bg-sssiRedTint border border-hairline hover:border-sssiRedBorder font-mono text-[10px] font-semibold text-ink hover:text-sssiRed transition-colors cursor-pointer">#${a(d.label)}</button>`).join("");H.innerHTML=`
        ${l?`<img src="${a(l)}" alt="${a(e.coverImageAlt||e.title)}" class="w-full max-h-72 object-cover rounded-xl border border-hairline" />`:""}
        <div>
          <h2 id="qr-modal-title" class="font-display font-extrabold text-2xl sm:text-3xl text-ink leading-tight tracking-tight">${a(e.title)}</h2>
          <div class="mt-2.5 font-mono text-[11px] text-subtle flex flex-wrap items-center gap-x-2 gap-y-1">
            <span class="text-ink font-semibold">By ${a(e.authorName||"Manila Editorial Desk")}</span>
            <span aria-hidden="true">&bull;</span>
            <span>${a(O(e.badgeDate||e.publishedAt))}</span>
            <span aria-hidden="true">&bull;</span>
            <span>${e.readingTimeMin||1} min read</span>
          </div>
        </div>
        ${e.summary?`<p class="border-l-4 border-l-sssiRed bg-offwhite px-4 py-3 rounded-r-xl text-sm text-muted leading-relaxed">${a(e.summary)}</p>`:""}
        <div class="sssi-prose pt-2 border-t border-hairline">${String(e.bodyHtml??"")}</div>
        ${p?`<div class="pt-4 border-t border-hairline flex flex-wrap items-center gap-1.5"><span class="font-mono text-[10px] font-bold uppercase tracking-wider text-subtle mr-1">Keywords:</span>${p}</div>`:""}
        ${ne(e.resourceUrl||e.sourceUrl||e.videoUrl)}
      `,x.open||x.showModal(),H.scrollTop=0},ye=async e=>{const t=s.postsBySlug.get(e);if(t&&t.bodyHtml!==void 0){de(t);return}try{const n=await fetch(`/api/insights.php?slug=${encodeURIComponent(e)}`,{headers:{Accept:"application/json"}}),i=n.ok?await n.json().catch(()=>null):null;i?.ok&&i.post&&(s.postsBySlug.set(i.post.slug,i.post),de(i.post))}catch{}},C=async(e,t=!0)=>{if(!(!P||!S||!N||!j)){x?.open&&x.close(),s.articleSlug=e,j.classList.add("hidden"),N.classList.add("hidden"),P.classList.remove("hidden"),t&&b(!1),S.innerHTML=`
        <div class="bg-white rounded-2xl border border-hairline p-8 sm:p-12 animate-pulse space-y-4">
          <div class="h-4 w-40 rounded bg-stone"></div>
          <div class="h-8 w-5/6 rounded bg-stone"></div>
          <div class="h-4 w-1/3 rounded bg-stone"></div>
          <div class="pt-6 space-y-3">
            <div class="h-3.5 w-full rounded bg-stone"></div>
            <div class="h-3.5 w-11/12 rounded bg-stone"></div>
            <div class="h-3.5 w-4/5 rounded bg-stone"></div>
          </div>
        </div>
      `,window.scrollTo({top:0,behavior:"smooth"});try{const n=await fetch(`/api/insights.php?slug=${encodeURIComponent(e)}`,{headers:{Accept:"application/json"}}),i=await n.json().catch(()=>null);if(!n.ok||!i?.ok||!i.post){document.title="Article Not Found | Sea Sunshine Shipping",V(null),S.innerHTML=`
            <div class="bg-white rounded-2xl border border-hairline p-10 text-center space-y-4 shadow-xs">
              <div class="font-mono text-[11px] font-bold uppercase tracking-widest text-sssiRed">404 &bull; Not Found</div>
              <h1 class="font-display font-extrabold text-2xl sm:text-3xl text-ink">This article is unavailable.</h1>
              <p class="text-sm text-muted max-w-md mx-auto">It may have been archived, renamed, or unpublished by our Manila editorial desk.</p>
              <button type="button" data-back-to-index class="min-h-[44px] px-5 py-2.5 rounded-xl bg-sssiRed hover:bg-sssiRedHover text-white font-semibold text-xs inline-flex items-center gap-2 cursor-pointer">
                &larr; Back to All Articles
              </button>
            </div>
          `;return}const r=i.post,l=Array.isArray(i.related)?i.related:[];s.postsBySlug.set(r.slug,r),document.title=`${r.title} | Sea Sunshine Shipping`,V(r);const c=r.category||"News",p=r.audience||"All",d=r.circularCode||r.refCode||"",o=F(r.coverImageUrl),u=(r.tags||[]).map(w=>`<button type="button" data-fullpage-tag="${a(w.slug)}" class="px-3 py-1 rounded-full bg-stone hover:bg-sssiRedTint border border-hairline hover:border-sssiRedBorder font-mono text-[11px] font-semibold text-ink hover:text-sssiRed transition-colors cursor-pointer">#${a(w.label)}</button>`).join(""),q=p==="Principals"?`<div class="bg-ink text-white rounded-2xl p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                 <div>
                   <div class="font-mono text-[10px] font-bold uppercase tracking-widest text-sssiRedTint mb-1">For Ship Principals</div>
                   <h3 class="font-display font-bold text-xl">Need Pre-Vetted Filipino Crews?</h3>
                   <p class="text-xs sm:text-sm text-offwhite/80 mt-1">Start a 2026 DMW 150-day provisional onboarding dossier or browse our live anonymized standby crew list.</p>
                 </div>
                 <div class="flex flex-wrap gap-2.5 shrink-0">
                   <a href="/principals/crew-matrix/" class="min-h-[42px] px-4 py-2 rounded-xl bg-white text-ink hover:bg-stone font-semibold text-xs inline-flex items-center">View Standby Matrix</a>
                   <a href="/principal-portal/" class="min-h-[42px] px-4 py-2 rounded-xl bg-sssiRed hover:bg-sssiRedHover text-white font-semibold text-xs inline-flex items-center">Start Onboarding &rarr;</a>
                 </div>
               </div>`:p==="Seafarers"?`<div class="bg-sssiRedTint border border-sssiRedBorder rounded-2xl p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                   <div>
                     <div class="font-mono text-[10px] font-bold uppercase tracking-widest text-sssiRed mb-1">RA 12021 Sec. 31 &bull; Zero Placement Fee</div>
                     <h3 class="font-display font-bold text-xl text-ink">Ready for Your Next Contract?</h3>
                     <p class="text-xs sm:text-sm text-muted mt-1">Join the Sea Sunshine standby pool from your phone in under 2 minutes. No placement fee shall be charged to any Filipino seafarer.</p>
                   </div>
                   <a href="/seafarers/apply/" class="min-h-[44px] px-5 py-2.5 rounded-xl bg-sssiRed hover:bg-sssiRedHover text-white font-semibold text-xs inline-flex items-center shrink-0">Apply in 2 Minutes &rarr;</a>
                 </div>`:`<div class="bg-stone border border-hairline rounded-2xl p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                   <div>
                     <div class="font-mono text-[10px] font-bold uppercase tracking-widest text-sssiRed mb-1">Sea Sunshine Shipping, Inc.</div>
                     <h3 class="font-display font-bold text-xl text-ink">Connect with Our Manila Crewing Desk</h3>
                     <p class="text-xs sm:text-sm text-muted mt-1">Explore B2B fleet crewing services or join our ISO 9001-certified Filipino seafarer standby pool.</p>
                   </div>
                   <div class="flex flex-wrap gap-2.5 shrink-0">
                     <a href="/principals/" class="min-h-[42px] px-4 py-2 rounded-xl bg-white hover:bg-offwhite border border-hairline text-ink font-semibold text-xs inline-flex items-center">For Principals</a>
                     <a href="/seafarers/apply/" class="min-h-[42px] px-4 py-2 rounded-xl bg-sssiRed hover:bg-sssiRedHover text-white font-semibold text-xs inline-flex items-center">For Seafarers &rarr;</a>
                   </div>
                 </div>`;S.innerHTML=`
          <div class="sssi-no-print flex flex-wrap items-center justify-between gap-3 mb-6">
            <button type="button" data-back-to-index class="min-h-[40px] px-4 py-2 rounded-xl bg-white hover:bg-stone border border-hairline text-xs font-semibold text-ink inline-flex items-center gap-1.5 cursor-pointer">
              &larr; Back to All Articles
            </button>
            <div class="flex items-center gap-2">
              <button type="button" data-copy-fullpage="${a(r.slug)}" class="min-h-[40px] px-3.5 py-2 rounded-xl bg-white hover:bg-stone border border-hairline text-xs font-semibold text-ink inline-flex items-center gap-1.5 cursor-pointer">
                Copy Link
              </button>
              <button type="button" data-print-article class="min-h-[40px] px-3.5 py-2 rounded-xl bg-white hover:bg-stone border border-hairline text-xs font-semibold text-ink inline-flex items-center gap-1.5 cursor-pointer">
                Print
              </button>
            </div>
          </div>

          <article class="bg-white rounded-2xl border border-hairline p-6 sm:p-10 shadow-xs space-y-6">
            <nav aria-label="Breadcrumb" class="font-mono text-[11px] text-subtle flex flex-wrap items-center gap-2">
              <a href="/" class="hover:text-sssiRed">Home</a>
              <span aria-hidden="true">/</span>
              <button type="button" data-back-to-index class="hover:text-sssiRed cursor-pointer">News &amp; Insights</button>
              <span aria-hidden="true">/</span>
              <span class="text-ink font-semibold">${a(c)}</span>
            </nav>

            <header class="space-y-4">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono text-[10px] font-bold px-2.5 py-1 rounded ${_(c)}">${a(c)}</span>
                <span class="font-mono text-[10px] font-bold px-2.5 py-1 rounded ${K(p)}">${a(z(p))}</span>
                ${r.isFeatured?'<span class="font-mono text-[10px] font-bold px-2.5 py-1 rounded bg-sssiRed text-white">Featured</span>':""}
                ${d?`<span class="font-mono text-[10px] font-bold px-2.5 py-1 rounded bg-offwhite border border-hairline text-subtle">${a(d)}</span>`:""}
              </div>
              <h1 class="font-display font-extrabold text-3xl sm:text-4xl text-ink leading-[1.15] tracking-tight">${a(r.title)}</h1>
              ${r.summary?`<p class="text-base sm:text-lg text-muted leading-relaxed">${a(r.summary)}</p>`:""}
              <div class="pt-3 border-t border-hairline font-mono text-[11px] text-subtle flex flex-wrap items-center gap-x-2.5 gap-y-1">
                <span class="text-ink font-semibold">By ${a(r.authorName||"Manila Editorial Desk")}</span>
                <span aria-hidden="true">&bull;</span>
                <span>Published ${a(O(r.badgeDate||r.publishedAt))}</span>
                <span aria-hidden="true">&bull;</span>
                <span>${r.readingTimeMin||1} min read</span>
              </div>
            </header>

            ${o?`<figure><img src="${a(o)}" alt="${a(r.coverImageAlt||r.title)}" class="w-full max-h-[460px] object-cover rounded-2xl border border-hairline" /></figure>`:""}

            <div class="sssi-prose pt-2">${String(r.bodyHtml??"")}</div>

            ${u?`<div class="pt-6 border-t border-hairline flex flex-wrap items-center gap-2"><span class="font-mono text-[10px] font-bold uppercase tracking-wider text-subtle mr-1">Tagged Keywords:</span>${u}</div>`:""}

            ${ne(r.resourceUrl||r.sourceUrl||r.videoUrl)}
          </article>

          <div class="sssi-no-print mt-8">${q}</div>

          ${l.length>0?`
            <section class="sssi-no-print mt-12">
              <div class="flex items-center justify-between gap-4 mb-5">
                <h2 class="font-display font-bold text-xl text-ink">Related Articles</h2>
                <button type="button" data-back-to-index class="text-xs font-semibold text-sssiRed hover:underline cursor-pointer">View all &rarr;</button>
              </div>
              <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                ${l.map(w=>oe(w,!0)).join("")}
              </div>
            </section>
          `:""}
        `}catch{S.innerHTML=`
          <div class="bg-white rounded-2xl border border-hairline p-10 text-center space-y-4">
            <h1 class="font-display font-bold text-xl text-ink">Unable to load article right now.</h1>
            <button type="button" data-back-to-index class="min-h-[40px] px-4 py-2 rounded-xl bg-sssiRed text-white text-xs font-semibold cursor-pointer">&larr; Back to All Articles</button>
          </div>
        `}}},ce=()=>{s.audience="All",s.category="All",s.tag="",s.q="",s.page=1,h&&(h.value=""),g&&(g.classList.add("hidden"),g.classList.remove("inline-flex")),b(!0),m()};if(x&&!("closedBy"in HTMLDialogElement.prototype)){const e=n=>{const i=x.getBoundingClientRect();return n.clientX<i.left||n.clientX>i.right||n.clientY<i.top||n.clientY>i.bottom};let t=!1;x.addEventListener("pointerdown",n=>{t=e(n)}),x.addEventListener("pointerup",n=>{t&&e(n)&&x.close()})}xe?.addEventListener("click",()=>{s.activeModalSlug&&ie(s.activeModalSlug)});const pe=(e,t)=>{!t||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||e.button!==0||s.activeModalSlug&&(e.preventDefault(),C(s.activeModalSlug,!0))};T?.addEventListener("click",e=>pe(e,T)),E?.addEventListener("click",e=>pe(e,E)),W.forEach(e=>{e.addEventListener("click",()=>{s.audience=e.dataset.audienceTab||"All",s.page=1,b(!0),m()})}),Y.forEach(e=>{e.addEventListener("click",()=>{s.category=e.dataset.categoryTab||"All",s.page=1,b(!0),m()})});let J=null;h?.addEventListener("input",()=>{const e=h.value.trim();g&&(g.classList.toggle("hidden",!e),g.classList.toggle("inline-flex",!!e)),J&&clearTimeout(J),J=setTimeout(()=>{s.q=e,s.page=1,b(!0),m()},250)}),g?.addEventListener("click",()=>{h&&(h.value="",g.classList.add("hidden"),g.classList.remove("inline-flex"),s.q="",s.page=1,b(!0),m())}),R?.addEventListener("click",ce),A?.addEventListener("click",ce),document.addEventListener("click",e=>{const t=e.target;if(!t)return;const n=t.closest("[data-open-quickread]");if(n){e.preventDefault();const o=n.dataset.openQuickread;o&&ye(o);return}const i=t.closest("[data-open-fullpage]");if(i){const o=e;if(o.metaKey||o.ctrlKey||o.shiftKey||o.altKey||o.button!==0)return;e.preventDefault();const u=i.dataset.openFullpage;u&&C(u,!0);return}const r=t.closest("[data-filter-tag]");if(r){e.preventDefault();const o=r.dataset.filterTag||"";s.tag=s.tag===o?"":o,s.page=1,b(!0),m();return}const l=t.closest("[data-modal-tag]");if(l){e.preventDefault();const o=l.dataset.modalTag||"";x?.close(),s.tag=o,s.page=1,s.articleSlug?I(!0):b(!0),m(),window.scrollTo({top:0,behavior:"smooth"});return}const c=t.closest("[data-fullpage-tag]");if(c){e.preventDefault(),s.tag=c.dataset.fullpageTag||"",s.page=1,I(!0),m(),window.scrollTo({top:0,behavior:"smooth"});return}const p=t.closest("[data-page]");if(p&&!p.disabled){e.preventDefault();const o=parseInt(p.dataset.page||"1",10);o>0&&o!==s.page&&(s.page=o,b(!0),m(),y?.scrollIntoView({behavior:"smooth",block:"start"}));return}if(t.closest("[data-back-to-index]")){e.preventDefault(),I(!1),window.scrollTo({top:0,behavior:"smooth"});return}const d=t.closest("[data-copy-fullpage]");if(d){e.preventDefault();const o=d.dataset.copyFullpage||"";o&&ie(o);return}t.closest("[data-print-article]")&&(e.preventDefault(),document.body.classList.add("sssi-printing-article"),window.print(),setTimeout(()=>document.body.classList.remove("sssi-printing-article"),300))}),window.addEventListener("popstate",()=>{re(),s.articleSlug?C(s.articleSlug,!1):I(!1)}),re(),s.articleSlug?C(s.articleSlug,!1):m();const M=document.getElementById("newsletter-form"),ue=document.getElementById("nl-csrf"),Q=document.getElementById("nl-consent"),f=document.getElementById("nl-status"),k=document.getElementById("nl-submit");!M||!ue||!Q||!f||!k||(fetch("/api/csrf.php",{credentials:"same-origin"}).then(e=>e.ok?e.json():null).then(e=>{e&&typeof e.csrf_token=="string"&&(ue.value=e.csrf_token)}).catch(()=>{}),M.addEventListener("submit",async e=>{if(e.preventDefault(),!Q.checked){f.className="rounded-xl px-4 py-2.5 text-xs font-semibold bg-sssiRedTint border border-sssiRedBorder text-sssiRed",f.textContent="Check the RA 10173 / GDPR consent box to subscribe.",Q.focus();return}const t=new FormData(M),n={csrf_token:String(t.get("csrf_token")??""),website_url:String(t.get("website_url")??""),email:String(t.get("email")??"").trim(),audience:String(t.get("audience")??"Principal"),dpa_consent:"true"};k.disabled=!0;const i=k.innerHTML;k.textContent="Subscribing...";try{const r=await fetch("/api/newsletter.php",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:JSON.stringify(n)}),l=await r.json().catch(()=>null);r.ok&&l?.ok?(f.className="rounded-xl px-4 py-2.5 text-xs font-semibold bg-emerald-50 border border-emerald-200 text-emerald-800",f.textContent="Subscribed to Sea Sunshine News, Compliance & Stories.",M.reset(),window.sssiTrack?.("newsletter_subscribe",{audience:n.audience})):(f.className="rounded-xl px-4 py-2.5 text-xs font-semibold bg-sssiRedTint border border-sssiRedBorder text-sssiRed",f.textContent=l?.error||"Subscription requires the live cPanel PHP endpoint.")}catch{f.className="rounded-xl px-4 py-2.5 text-xs font-medium bg-offwhite border border-hairline text-ink",f.textContent="Subscription activates on live cPanel deployment."}finally{k.disabled=!1,k.innerHTML=i}}))}document.readyState==="loading"?document.addEventListener("DOMContentLoaded",ge,{once:!0}):ge();
