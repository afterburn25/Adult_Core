// Installed anonymous Theme Blueprint v2 section-art acceptance.
import {spawn} from 'node:child_process';
import {mkdirSync,mkdtempSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const input=JSON.parse(readFileSync(0,'utf8'));
if(process.env.AC_TEST_DB_CONFIRM!=='YES_THIS_IS_A_DISPOSABLE_DATABASE'
    ||!/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(input.origin)
    ||input.legacyBodyClass!=='theme-rose-ivory'
    ||typeof input.artifactPrefix!=='string'||!/^[a-z0-9-]{1,48}$/.test(input.artifactPrefix)
    ||!Array.isArray(input.routes)||input.routes.length<1||input.routes.length>16)
    throw Error('Disposable loopback fixture only');
for(const route of input.routes){
    if(typeof route.path!=='string'||!(route.path==='/'||/^\/p\/[a-z0-9][a-z0-9-]{0,79}$/.test(route.path))
        ||typeof route.page!=='string'||!/^[a-z][a-z_]{1,31}$/.test(route.page)
        ||route.path==='/'&&route.page!=='home'||route.path!=='/'&&route.page==='home'
        ||!Array.isArray(route.globals)||route.globals.length>4
        ||route.globals.some(role=>typeof role!=='string'||!/^[a-z][a-z0-9_]{1,63}$/.test(role))
        ||!route.sections||Array.isArray(route.sections)||typeof route.sections!=='object'
        ||Object.keys(route.sections).length>6
        ||(route.membershipNames!==undefined&&(!Array.isArray(route.membershipNames)
            ||route.membershipNames.length>12||route.membershipNames.some(name=>
                typeof name!=='string'||name.length<2||name.length>120)))
        ||(route.page==='membership'&&route.membershipNames===undefined)
        ||(route.membershipNames!==undefined&&!['home','membership'].includes(route.page))
        ||(route.teaser!==undefined&&(!route.teaser||Array.isArray(route.teaser)
            ||!['galleries','videos','updates'].includes(route.teaser.section)
            ||(route.page!=='home'&&route.teaser.section!==route.page)||typeof route.teaser.title!=='string'
            ||route.teaser.title.length<2||route.teaser.title.length>120))
        ||(route.catalog!==undefined&&(!route.catalog||Array.isArray(route.catalog)
            ||!['galleries','videos'].includes(route.catalog.section)
            ||route.catalog.section!==route.page||typeof route.catalog.title!=='string'
            ||route.catalog.title.length<2||route.catalog.title.length>120))
        ||(route.catalogs!==undefined&&(!Array.isArray(route.catalogs)||route.catalogs.length<1
            ||route.catalogs.length>4||route.catalog!==undefined||route.page!=='home'
            ||route.catalogs.some(catalog=>!catalog||Array.isArray(catalog)
                ||!['galleries','videos'].includes(catalog.section)
                ||typeof catalog.title!=='string'||catalog.title.length<2||catalog.title.length>120)))
        ||(['galleries','videos'].includes(route.page))!==(route.catalog!==undefined)
        ||(route.page==='updates'&&route.teaser===undefined)
        ||(route.teaser!==undefined&&!['home','updates'].includes(route.page))
        ||Object.entries(route.sections).some(([section,roles])=>
            !/^[a-z][a-z0-9-]{1,31}$/.test(section)||!Array.isArray(roles)||roles.length>8
            ||roles.some(role=>typeof role!=='string'||!/^[a-z][a-z0-9_]{1,63}$/.test(role))))
        throw Error('Invalid installed route fixture');
}

const profile=mkdtempSync(join(tmpdir(),'ac-theme-section-art-'));
const browser=spawn(process.env.CHROMIUM_BIN||'google-chrome',[
    '--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--no-first-run',
    '--no-default-browser-check','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'
],{stdio:['ignore','ignore','pipe'],detached:true});
let startupError='',launchError=null,ws,sequence=0,checks=0;
browser.stderr.on('data',chunk=>{startupError=(startupError+chunk.toString()).slice(-4096);});
browser.on('error',error=>{launchError=error;});
const pending=new Map();
function check(value,label){if(!value)throw Error(label);checks++;}
async function until(fn,label,attempts=120){
    for(let i=0;i<attempts;i++){const result=await fn();if(result)return result;await delay(100);}
    throw Error(label);
}

try{
    const port=await until(()=>{
        if(launchError||browser.exitCode!==null||browser.signalCode!==null)
            throw Error('Browser exited: '+(launchError?.message||browser.exitCode||browser.signalCode)+' '+startupError);
        try{return Number(readFileSync(join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]);}catch{return 0;}
    },'Browser did not start',300);
    const endpoint='http://127.0.0.1:'+port;
    const target=await until(async()=>{
        try{return (await (await fetch(endpoint+'/json/list')).json()).find(item=>item.type==='page');}
        catch{return null;}
    },'Browser target unavailable');
    if(!target.webSocketDebuggerUrl.startsWith('ws://127.0.0.1:'+port+'/'))
        throw Error('Unexpected browser endpoint');
    ws=new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
    ws.addEventListener('message',event=>{
        const response=JSON.parse(event.data),entry=pending.get(response.id);
        if(entry){pending.delete(response.id);response.error?entry.reject(Error('Browser command refused')):entry.resolve(response.result);}
    });
    async function send(method,params={}){
        const id=++sequence;
        return await new Promise((resolve,reject)=>{pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}));});
    }
    async function evaluate(expression,context='page inspection'){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if(result.exceptionDetails){
            const detail=result.exceptionDetails;
            const description=detail.exception?.description||detail.exception?.value||detail.text||'unknown exception';
            throw Error(context+' failed: '+description+' @ '+(detail.lineNumber??'?')+':'+(detail.columnNumber??'?'));
        }
        return result.result.value;
    }
    async function visit(path){
        const expected=new URL(path,input.origin).href;
        const response=await send('Page.navigate',{url:expected});
        if(response.errorText)throw Error('Navigation failed');
        await until(async()=>{try{return await evaluate('location.href==='+JSON.stringify(expected)+'&&document.readyState==="complete"');}catch{return false;}},'Unexpected route '+path);
    }
    await send('Page.enable');
    await send('DOM.enable');
    await send('CSS.enable');
    async function settleHeaderCta(){
        await evaluate(`(async()=>{
            const node=document.querySelector('.site-header .site-join');
            if(!node)return;
            await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
            await Promise.all(node.getAnimations().map(animation=>animation.finished.catch(()=>{})));
            await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
        })()`,'settled header CTA transitions');
    }
    async function forceHeaderCtaState(pseudoClasses){
        const documentNode=await send('DOM.getDocument',{depth:0});
        const match=await send('DOM.querySelector',{
            nodeId:documentNode.root.nodeId,selector:'.site-header .site-join'
        });
        if(!match.nodeId)throw Error('Installed header CTA unavailable');
        await send('CSS.forcePseudoState',{nodeId:match.nodeId,forcedPseudoClasses:pseudoClasses});
        await settleHeaderCta();
    }
    async function headerCtaFact(){
        return await evaluate(`(()=>{
            const node=document.querySelector('.site-header .site-join'),style=getComputedStyle(node);
            const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
            const context=canvas.getContext('2d',{willReadFrequently:true});
            const color=value=>{context.clearRect(0,0,1,1);context.fillStyle='#000';
                context.fillStyle=value.trim();context.fillRect(0,0,1,1);
                const pixel=context.getImageData(0,0,1,1).data;
                return {rgb:[pixel[0],pixel[1],pixel[2]],alpha:pixel[3]/255};};
            const luminance=rgb=>{const channel=rgb.map(value=>{value/=255;
                return value<=.04045?value/12.92:((value+.055)/1.055)**2.4;});
                return .2126*channel[0]+.7152*channel[1]+.0722*channel[2];};
            const ratio=(first,second)=>{const a=luminance(first),b=luminance(second);
                return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);};
            const actual=color(style.color),expected=color(style.getPropertyValue('--pt-header-cta-ink'));
            const background=color(style.backgroundColor),expectedBackground=color(style.getPropertyValue('--pt-accent'));
            return {actual:actual.rgb,expected:expected.rgb,background:background.rgb,
                expectedBackground:expectedBackground.rgb,backgroundImage:style.backgroundImage,
                ratio:ratio(actual.rgb,background.rgb)};
        })()`,'header CTA token inspection');
    }
    const exactRgb=(actual,expected)=>actual.every((value,index)=>Math.abs(value-expected[index])<=1);
    for(const width of [1440,1200,820,390]){
        const label=width===1440?'desktop':(width===1200?'intermediate':(width===820?'tablet':'mobile'));
        await send('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:(width===820?1180:1100),deviceScaleFactor:1,mobile:false});
        for(const route of input.routes){
            await visit(route.path);
            await evaluate(`document.body.classList.add(${JSON.stringify(input.legacyBodyClass)})`,
                label+' '+route.path+' retained legacy body class');
            // Adding the retained class after load (test-only) starts the real
            // CTA transitions. Await the element's actual transition promises
            // and two render frames so assertions measure the same final
            // cascade as pages that carry both classes from first paint.
            await settleHeaderCta();
            const headerCtaStates=[];
            for(const [state,pseudoClasses] of [['normal',[]],['hover',['hover']],
                ['focus',['focus','focus-visible']]]){
                await forceHeaderCtaState(pseudoClasses);
                const stateFact=await headerCtaFact();
                headerCtaStates.push({state,...stateFact});
                check(exactRgb(stateFact.actual,stateFact.expected)
                        &&exactRgb(stateFact.background,stateFact.expectedBackground)
                        &&stateFact.backgroundImage==='none'&&stateFact.ratio>=4.5,
                    label+' '+route.path+' '+state+' header CTA uses audited tokens '
                        +JSON.stringify(stateFact));
            }
            await forceHeaderCtaState([]);
            const artCount=await evaluate('document.querySelectorAll("[data-theme-section-art]").length',
                label+' '+route.path+' section count');
            for(let index=0;index<artCount;index++){
                await evaluate(`document.querySelectorAll('[data-theme-section-art]')[${index}].scrollIntoView({block:'center'})`,
                    label+' '+route.path+' section '+index+' scroll');
                await until(async()=>await evaluate(`[...document.querySelectorAll('[data-theme-section-art]')[${index}].querySelectorAll('img')]
                    .every(image=>image.complete&&image.naturalWidth>0)`,label+' '+route.path+' section '+index+' decode'),
                    label+' '+route.path+' section '+index+' artwork did not decode');
            }
            const facts=await evaluate(`(() => {
                const canvas=document.createElement('canvas');canvas.width=canvas.height=1;
                const context=canvas.getContext('2d',{willReadFrequently:true});
                const color=value=>{
                    context.clearRect(0,0,1,1);context.fillStyle='#000';context.fillStyle=value.trim();
                    context.fillRect(0,0,1,1);const pixel=context.getImageData(0,0,1,1).data;
                    return {rgb:[pixel[0],pixel[1],pixel[2]],alpha:pixel[3]/255};
                };
                const luminance=rgb=>{
                    const channel=rgb.map(value=>{value/=255;return value<=.04045?value/12.92:((value+.055)/1.055)**2.4;});
                    return .2126*channel[0]+.7152*channel[1]+.0722*channel[2];
                };
                const ratio=(first,second)=>{const a=luminance(first),b=luminance(second);return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);};
                const composite=(top,bottom)=>top.rgb.map((value,index)=>value*top.alpha+bottom[index]*(1-top.alpha));
                const surface=node=>{
                    const chain=[];for(let current=node;current;current=current.parentElement)chain.unshift(current);
                    return chain.reduce((bottom,current)=>{
                        const top=color(getComputedStyle(current).backgroundColor);
                        return composite(top,bottom);
                    },[255,255,255]);
                };
                const art=[...document.querySelectorAll('[data-theme-section-art]')];
                const sectionMap=Object.fromEntries(art.map(wrapper=>[wrapper.dataset.themeSectionArt,
                    [...wrapper.querySelectorAll('[data-theme-role]')].map(node=>node.dataset.themeRole)]));
                const contrast=art.every(wrapper=>{
                    const style=getComputedStyle(wrapper.closest('.theme-v2-section'));
                    const textColors=['--pt-ink','--pt-muted','--pt-accent']
                        .map(name=>color(style.getPropertyValue(name)));
                    return ['--theme-section-scrim-start','--theme-section-scrim-soft','--theme-section-scrim-end']
                        .map(name=>color(style.getPropertyValue(name))).every(overlay=>
                            [[0,0,0],[255,255,255]].every(base=>textColors.every(text=>
                                ratio(text.rgb,composite(overlay,base))>=4.5)));
                });
                const highlightFacts=[...document.querySelectorAll(
                    '.theme-v2-component-highlights .theme-v2-highlights > .site-highlights > div')].map(card=>{
                    const section=card.closest('.theme-v2-section'),sectionStyle=getComputedStyle(section);
                    const cardSurface=surface(card);
                    const entries=[['.highlight-number','--pt-accent'],['strong','--pt-ink'],['p','--pt-muted']]
                        .map(([selector,token])=>{
                            const node=card.querySelector(selector);
                            const actual=color(getComputedStyle(node).color);
                            const expected=color(sectionStyle.getPropertyValue(token));
                            return {selector,actual:actual.rgb,expected:expected.rgb,
                                ratio:ratio(actual.rgb,cardSurface)};
                        });
                    return {surface:cardSurface,entries};
                });
                const highlightContrast=highlightFacts.every(card=>card.entries.every(entry=>
                    entry.ratio>=4.5&&entry.actual.every((value,index)=>Math.abs(value-entry.expected[index])<=1)));
                const componentTextFacts=[
                    ...[...document.querySelectorAll('.theme-v2-component-hero .theme-composition-rail strong')]
                        .map(node=>({node,role:'hero rail title',token:'--pt-ink'})),
                    ...[...document.querySelectorAll('.theme-v2-component-callout .theme-v2-section-content>div:first-child>p, .theme-v2-component-callout .theme-v2-section-content>div:first-child>small')]
                        .map(node=>({node,role:'callout copy',token:'--pt-muted'})),
                    ...[...document.querySelectorAll('.public-site.professional-theme .site-join')]
                        .map(node=>({node,role:'header CTA',token:'--pt-header-cta-ink',backgroundToken:'--pt-accent'})),
                    ...[...document.querySelectorAll('.public-site.professional-theme .site-footer .footer-inner>span')]
                        .map(node=>({node,role:'footer metadata',token:'--pt-footer-meta'}))
                ].map(({node,role,token,backgroundToken})=>{
                    const style=getComputedStyle(node),actual=color(style.color);
                    const expected=color(style.getPropertyValue(token));
                    const actualBackground=backgroundToken?color(style.backgroundColor):null;
                    const expectedBackground=backgroundToken?color(style.getPropertyValue(backgroundToken)):null;
                    const background=surface(node);
                    return {tag:node.tagName.toLowerCase(),role,token,actual:actual.rgb,expected:expected.rgb,
                        backgroundToken,actualBackground:actualBackground?.rgb,expectedBackground:expectedBackground?.rgb,
                        ratio:ratio(actual.rgb,background)};
                });
                const componentTextBound=componentTextFacts.length>=1&&componentTextFacts.every(entry=>
                    entry.ratio>=4.5&&entry.actual.every((value,index)=>Math.abs(value-entry.expected[index])<=1)
                    &&(!entry.backgroundToken||entry.actualBackground.every((value,index)=>
                        Math.abs(value-entry.expectedBackground[index])<=1)));
                const heroSection=document.querySelector('.theme-v2-component-hero');
                const heroContent=heroSection?.querySelector(':scope > .theme-v2-section-content');
                const heroChildren=[...(heroContent?.children||[])];
                const heroSectionStyle=heroSection&&getComputedStyle(heroSection);
                const heroContentStyle=heroContent&&getComputedStyle(heroContent);
                const heroSectionRect=heroSection?.getBoundingClientRect();
                const heroContentRect=heroContent?.getBoundingClientRect();
                const heroRects=heroChildren.map(child=>child.getBoundingClientRect());
                const heroChildFacts=heroChildren.map((child,index)=>{
                    const rect=heroRects[index],style=getComputedStyle(child);
                    return {className:child.className,transform:style.transform,
                        offsetLeft:child.offsetLeft,offsetTop:child.offsetTop,
                        offsetWidth:child.offsetWidth,offsetHeight:child.offsetHeight,
                        left:rect.left,right:rect.right,top:rect.top,bottom:rect.bottom};
                });
                const heroHeading=heroContent?.querySelector('h1');
                const heroHeadingBox=heroHeading?.closest('.theme-v2-heading');
                const heroRail=heroContent?.querySelector('.theme-composition-rail');
                const heroColumnWidths=heroContentStyle?.gridTemplateColumns.split(' ').filter(Boolean).map(parseFloat)||[];
                const composition=document.querySelector('.theme-composition');
                const heroProfile=['editorial','lounge','club-stage','diary','collage','screening']
                    .find(profile=>composition?.classList.contains('theme-hero-'+profile))||'default';
                const heroInnerWidth=heroSection
                    ?heroSection.clientWidth-parseFloat(heroSectionStyle.paddingLeft)-parseFloat(heroSectionStyle.paddingRight):0;
                const heroGeometry=heroSection===null?null:{
                    columns:heroColumnWidths.length,
                    columnRatio:heroColumnWidths.length===2?heroColumnWidths[0]/heroColumnWidths[1]:null,
                    profile:heroProfile,
                    headingOrder:heroHeadingBox?Number(getComputedStyle(heroHeadingBox).order):null,
                    railOrder:heroRail?Number(getComputedStyle(heroRail).order):null,
                    headingBeforeRail:!!heroHeadingBox&&!!heroRail
                        &&heroHeadingBox.getBoundingClientRect().left<heroRail.getBoundingClientRect().left,
                    contentUsesInnerWidth:Math.abs(heroContentRect.width-heroInnerWidth)<=2,
                    layoutChildrenBounded:heroChildFacts.every(child=>child.offsetLeft>=-1&&child.offsetTop>=-1
                        &&child.offsetLeft+child.offsetWidth<=heroContent.clientWidth+1
                        &&child.offsetTop+child.offsetHeight<=heroContent.clientHeight+1
                        &&child.offsetWidth>0&&child.offsetHeight>0),
                    visualChildrenSafe:heroChildFacts.every(child=>child.left>=heroSectionRect.left-1
                        &&child.right<=heroSectionRect.right+1&&child.top>=heroSectionRect.top-1
                        &&child.bottom<=heroSectionRect.bottom+1&&child.left>=-1&&child.right<=innerWidth+1),
                    childrenSeparate:heroRects.every((first,index)=>heroRects.slice(index+1).every(second=>
                        first.right<=second.left+1||second.right<=first.left+1
                        ||first.bottom<=second.top+1||second.bottom<=first.top+1)),
                    headingFits:!!heroHeading&&heroHeading.scrollWidth<=heroHeading.clientWidth+1
                        &&heroHeading.getBoundingClientRect().right<=heroContentRect.right+1,
                    bounded:heroContentRect.left>=heroSectionRect.left-1&&heroContentRect.right<=heroSectionRect.right+1,
                    children:heroChildFacts
                };
                const ownerSection=document.querySelector('.theme-v2-component-owner-content')
                    ||document.querySelector('.theme-v2-component-gallery-collections,.theme-v2-component-video-feature,.theme-v2-component-biography,.theme-v2-component-update-journal,.theme-v2-component-membership-comparison,.theme-v2-component-support-contact');
                const ownerContent=ownerSection?.querySelector(':scope > .theme-v2-section-content');
                const ownerHeader=ownerContent?.querySelector(':scope > header');
                const specializedOwner=!!ownerSection&&!ownerSection.classList.contains('theme-v2-component-owner-content');
                const ownerBody=ownerContent?.querySelector(':scope > .theme-v2-owner-content-body,:scope > .public-catalog,:scope > .public-teaser-snapshot,:scope > [data-public-membership-options],:scope > .theme-biography-body,:scope > .theme-support-copy');
                const ownerSectionRect=ownerSection?.getBoundingClientRect();
                const ownerContentRect=ownerContent?.getBoundingClientRect();
                const ownerHeaderRect=ownerHeader?.getBoundingClientRect();
                const ownerBodyRect=ownerBody?.getBoundingClientRect();
                const ownerSectionStyle=ownerSection&&getComputedStyle(ownerSection);
                const ownerColumns=ownerContent
                    ?getComputedStyle(ownerContent).gridTemplateColumns.split(' ').filter(Boolean).length:0;
                const ownerInnerWidth=ownerSection
                    ?ownerSection.clientWidth-parseFloat(ownerSectionStyle.paddingLeft)-parseFloat(ownerSectionStyle.paddingRight):0;
                const ownerGeometry=ownerSection===null?null:{
                    specialized:specializedOwner,
                    columns:ownerColumns,
                    contentUsesInnerWidth:Math.abs(ownerContentRect.width-ownerInnerWidth)<=2,
                    bodyUsesAvailableWidth:ownerBodyRect.width>=ownerContentRect.width*(innerWidth>1000?.55:.98),
                    ordered:specializedOwner?true:(innerWidth>1000
                        ?ownerHeaderRect.right<=ownerBodyRect.left+1&&Math.abs(ownerHeaderRect.top-ownerBodyRect.top)<=2
                        :ownerHeaderRect.bottom<=ownerBodyRect.top+1),
                    bounded:ownerContentRect.left>=ownerSectionRect.left-1&&ownerContentRect.right<=ownerSectionRect.right+1
                        &&ownerBodyRect.left>=ownerContentRect.left-1&&ownerBodyRect.right<=ownerContentRect.right+1
                };
                const membership=document.querySelector('[data-public-membership-options]');
                const membershipGrid=membership?.querySelector('.public-membership-grid');
                const membershipCards=[...(membershipGrid?.querySelectorAll('.public-membership-option')||[])];
                const membershipRect=membership?.getBoundingClientRect();
                const membershipContentRect=membership?.closest('.theme-v2-section-content')?.getBoundingClientRect();
                const cardRects=membershipCards.map(card=>card.getBoundingClientRect());
                const titleLines=membershipCards.map(card=>{
                    const heading=card.querySelector('h3');if(!heading)return 0;
                    const range=document.createRange();range.selectNodeContents(heading);
                    return range.getClientRects().length;
                });
                const membershipGeometry=membership===null?null:{
                    insideViewport:membershipRect.left>=-1&&membershipRect.right<=innerWidth+1&&membershipRect.width>0,
                    cardsBounded:cardRects.every(rect=>rect.left>=membershipRect.left-1&&rect.right<=membershipRect.right+1
                        &&rect.width>0&&rect.height>0),
                    cardsSeparate:cardRects.every((first,index)=>cardRects.slice(index+1).every(second=>
                        first.right<=second.left+1||second.right<=first.left+1
                        ||first.bottom<=second.top+1||second.bottom<=first.top+1)),
                    columns:membershipGrid?getComputedStyle(membershipGrid).gridTemplateColumns.split(' ').filter(Boolean).length:0,
                    usesOwnerBody:!!ownerBodyRect&&Math.abs(membershipRect.width-ownerBodyRect.width)<=2,
                    usesComponentContent:!!membershipContentRect
                        &&Math.abs(membershipRect.width-membershipContentRect.width)<=2,
                    minimumCardWidth:cardRects.length?Math.min(...cardRects.map(rect=>rect.width)):null,
                    maximumTitleLines:titleLines.length?Math.max(...titleLines):null
                };
                const teaser=document.querySelector('[data-public-teaser-snapshot]');
                const teaserGrid=teaser?.querySelector('.public-teaser-grid');
                const teaserCards=[...(teaserGrid?.querySelectorAll('.public-teaser-card')||[])];
                const teaserRect=teaser?.getBoundingClientRect();
                const teaserContentRect=teaser?.closest('.theme-v2-section-content')?.getBoundingClientRect();
                const teaserCardRects=teaserCards.map(card=>card.getBoundingClientRect());
                const teaserTitleLines=teaserCards.map(card=>{
                    const heading=card.querySelector('h3');if(!heading)return 0;
                    const range=document.createRange();range.selectNodeContents(heading);
                    return range.getClientRects().length;
                });
                const teaserGeometry=teaser===null?null:{
                    section:teaser.dataset.publicTeaserSnapshot,
                    insideViewport:teaserRect.left>=-1&&teaserRect.right<=innerWidth+1&&teaserRect.width>0,
                    cardsBounded:teaserCardRects.every(rect=>rect.left>=teaserRect.left-1&&rect.right<=teaserRect.right+1
                        &&rect.width>0&&rect.height>0),
                    cardCount:teaserCards.length,
                    usesOwnerBody:!!ownerBodyRect&&Math.abs(teaserRect.width-ownerBodyRect.width)<=2,
                    usesComponentContent:!!teaserContentRect&&Math.abs(teaserRect.width-teaserContentRect.width)<=2,
                    columns:teaserGrid?getComputedStyle(teaserGrid).gridTemplateColumns.split(' ').filter(Boolean).length:0,
                    minimumCardWidth:teaserCardRects.length?Math.min(...teaserCardRects.map(rect=>rect.width)):null,
                    maximumTitleLines:teaserTitleLines.length?Math.max(...teaserTitleLines):null,
                    headingTokenBound:teaserCards.every(card=>{
                        const heading=card.querySelector('h3');if(!heading)return false;
                        const style=getComputedStyle(heading),actual=color(style.color).rgb;
                        const expected=color(style.getPropertyValue('--pt-ink')).rgb;
                        return actual.every((value,index)=>Math.abs(value-expected[index])<=1);
                    }),
                    textContrast:teaserCards.every(card=>[...card.querySelectorAll('h3,p')].every(node=>
                        ratio(color(getComputedStyle(node).color).rgb,surface(node))>=4.5))
                };
                const catalog=document.querySelector('[data-public-catalog]');
                const catalogGrid=catalog?.querySelector('.public-catalog-grid');
                const catalogCards=[...(catalogGrid?.querySelectorAll('.public-catalog-card')||[])];
                const catalogRect=catalog?.getBoundingClientRect();
                const catalogCardRects=catalogCards.map(card=>card.getBoundingClientRect());
                const catalogControlFacts=[...(catalog?.querySelectorAll('input,select,button')||[])].map(control=>{
                    const rect=control.getBoundingClientRect();return {tag:control.tagName.toLowerCase(),
                        width:rect.width,height:rect.height,left:rect.left,right:rect.right,
                        bounded:rect.left>=catalogRect.left-1&&rect.right<=catalogRect.right+1};
                });
                const catalogGeometry=catalog===null?null:{
                    section:catalog.dataset.publicCatalog,
                    insideViewport:catalogRect.left>=-1&&catalogRect.right<=innerWidth+1&&catalogRect.width>0,
                    cardsBounded:catalogCardRects.every(rect=>rect.left>=catalogRect.left-1&&rect.right<=catalogRect.right+1
                        &&rect.width>0&&rect.height>0),
                    usesOwnerBody:!!ownerBodyRect&&Math.abs(catalogRect.width-ownerBodyRect.width)<=2,
                    columns:catalogGrid?getComputedStyle(catalogGrid).gridTemplateColumns.split(' ').filter(Boolean).length:0,
                    minimumCardWidth:catalogCardRects.length?Math.min(...catalogCardRects.map(rect=>rect.width)):null,
                    controls:catalogControlFacts.length===3&&catalogControlFacts.every(control=>
                        control.width>=44&&control.height>=44&&control.bounded),
                    controlFacts:catalogControlFacts,
                    textContrast:catalogCards.every(card=>[...card.querySelectorAll('h3,p,.public-catalog-meta')].every(node=>
                        ratio(color(getComputedStyle(node).color).rgb,surface(node))>=4.5))
                };
                return {
                status:document.body.classList.contains('professional-theme'),
                legacyClass:document.body.classList.contains(${JSON.stringify(input.legacyBodyClass)}),
                schema:document.querySelector('.theme-composition')?.dataset.themeSchema,
                page:document.body.classList.contains(${JSON.stringify('theme-page-')}+${JSON.stringify(route.page)}),
                coreCss:[...document.styleSheets].some(sheet=>new URL(sheet.href).pathname==='/assets/theme-public-components.css'),
                sectionMap,
                globalRoles:[...document.querySelectorAll('.theme-public-scene [data-theme-role]')].map(node=>node.dataset.themeRole),
                loading:Object.fromEntries(art.map(wrapper=>[wrapper.dataset.themeSectionArt,
                    [...wrapper.querySelectorAll('img')].map(image=>({loading:image.getAttribute('loading'),decoding:image.getAttribute('decoding'),priority:image.getAttribute('fetchpriority')}))])),
                contrast,
                highlightFacts,
                highlightContrast,
                componentTextFacts,
                componentTextBound,
                heroGeometry,
                ownerGeometry,
                demo:[...document.images].some(image=>/demo-|demo-creator/.test(image.getAttribute('src')||'')),
                remote:[...document.querySelectorAll('[src]')].some(node=>/^https?:/.test(node.getAttribute('src')||'')),
                privateMedia:[...document.querySelectorAll('[src],[href]')].some(node=>{
                    const value=node.getAttribute('src')||node.getAttribute('href')||'';
                    return value.includes('/private-media/')||value.includes('/members/library/');
                }),
                prices:document.body.innerText.includes('$9.99')
                    ||document.body.innerText.includes('/ month')||document.body.innerText.includes('/month'),
                membershipCount:document.querySelectorAll('[data-public-membership-options]').length,
                membershipNames:membershipCards.map(card=>card.querySelector('h3')?.textContent||''),
                membershipEmpty:membership?.querySelector('[data-public-membership-empty]')!==null,
                membershipGeometry,
                teaserCount:document.querySelectorAll('[data-public-teaser-snapshot]').length,
                teaserTitle:teaserCards[0]?.querySelector('h3')?.textContent||'',
                teaserEmpty:teaser?.querySelector('[data-public-teaser-empty]')!==null,
                teaserGeometry,
                catalogCount:document.querySelectorAll('[data-public-catalog]').length,
                catalogs:[...document.querySelectorAll('[data-public-catalog]')].map(catalog=>({
                    section:catalog.dataset.publicCatalog||'',
                    title:catalog.querySelector('.public-catalog-card h3')?.textContent||''
                })),
                videoFeatureCount:document.querySelectorAll('[data-public-video-feature]').length,
                videoFeatureTitle:document.querySelector('[data-public-video-feature] .public-catalog-card h3')?.textContent||'',
                catalogTitle:catalogCards[0]?.querySelector('h3')?.textContent||'',
                catalogEmpty:catalog?.querySelector('[data-public-catalog-empty]')!==null,
                catalogGeometry,
                overflow:document.documentElement.scrollWidth>innerWidth+1
            };})()`,label+' '+route.path+' facts');
            check(facts.status&&facts.legacyClass&&facts.schema==='v2'&&facts.page&&facts.coreCss,
                label+' '+route.path+' signed core composition with persisted legacy class');
            check(JSON.stringify(facts.sectionMap)===JSON.stringify(route.sections),label+' '+route.path+' exact signed section-art map');
            check(JSON.stringify(facts.globalRoles)===JSON.stringify(route.globals),
                label+' '+route.path+' exact core-allowed global layers');
            check(Object.entries(facts.loading).every(([section,images])=>images.every(image=>
                image.decoding==='async'&&(section==='lead'
                    ?image.loading==='eager'&&image.priority==='high'
                    :image.loading==='lazy'&&image.priority===null))),label+' '+route.path+' bounded image loading policy');
            check(facts.contrast,label+' '+route.path+' theme-aware section contrast over dark and light art');
            const expectsHighlights=Object.hasOwn(route.sections,'highlights');
            check((!expectsHighlights&&facts.highlightFacts.length===0)
                ||(expectsHighlights&&facts.highlightFacts.length===3&&facts.highlightContrast),
                label+' '+route.path+' rendered highlight descendants use contrast-safe computed colors and surfaces');
            check(facts.componentTextBound,
                label+' '+route.path+' hero and callout text uses contrast-safe audited tokens '
                    +JSON.stringify(facts.componentTextFacts));
            const expectedHeroColumns=width<=1000||facts.heroGeometry?.profile==='club-stage'?1:2;
            const wideProfile=width<=1000||facts.heroGeometry?.profile==='club-stage'
                ||(facts.heroGeometry?.profile==='editorial'
                    &&Math.abs(facts.heroGeometry.columnRatio-1.12/.88)<=.02
                    &&facts.heroGeometry.headingOrder===0&&facts.heroGeometry.railOrder===0
                    &&!facts.heroGeometry.headingBeforeRail)
                ||(facts.heroGeometry?.profile==='lounge'
                    &&Math.abs(facts.heroGeometry.columnRatio-.95/1.05)<=.02
                    &&facts.heroGeometry.headingOrder===0&&facts.heroGeometry.railOrder===0
                    &&!facts.heroGeometry.headingBeforeRail)
                ||(facts.heroGeometry?.profile==='diary'
                    &&Math.abs(facts.heroGeometry.columnRatio-.85/1.15)<=.02
                    &&facts.heroGeometry.headingOrder===0&&facts.heroGeometry.railOrder===0
                    &&facts.heroGeometry.headingBeforeRail)
                ||(facts.heroGeometry?.profile==='collage'
                    &&Math.abs(facts.heroGeometry.columnRatio-.72/1.28)<=.02
                    &&facts.heroGeometry.headingOrder===2&&facts.heroGeometry.railOrder===0
                    &&!facts.heroGeometry.headingBeforeRail)
                ||(facts.heroGeometry?.profile==='screening'
                    &&Math.abs(facts.heroGeometry.columnRatio-.88/1.12)<=.02
                    &&facts.heroGeometry.headingOrder===0&&facts.heroGeometry.railOrder===-1
                    &&!facts.heroGeometry.headingBeforeRail)
                ||(facts.heroGeometry?.profile==='default'
                    &&Math.abs(facts.heroGeometry.columnRatio-1.3/.7)<=.02
                    &&facts.heroGeometry.headingOrder===0&&facts.heroGeometry.railOrder===0
                    &&facts.heroGeometry.headingBeforeRail);
            check(facts.heroGeometry?.columns===expectedHeroColumns&&wideProfile
                &&facts.heroGeometry.contentUsesInnerWidth&&facts.heroGeometry.layoutChildrenBounded
                &&facts.heroGeometry.visualChildrenSafe
                &&facts.heroGeometry.childrenSeparate&&facts.heroGeometry.headingFits&&facts.heroGeometry.bounded,
                label+' '+route.path+' hero wrapper preserves profile columns without clipped content '
                    +JSON.stringify(facts.heroGeometry));
            check((facts.ownerGeometry?.specialized?facts.ownerGeometry.columns>=1
                    :facts.ownerGeometry?.columns===(width>1000?2:1))
                &&facts.ownerGeometry.contentUsesInnerWidth&&facts.ownerGeometry.bodyUsesAvailableWidth
                &&facts.ownerGeometry.ordered&&facts.ownerGeometry.bounded,
                label+' '+route.path+' owner-content wrapper preserves usable header and body columns');
            check(!facts.demo&&!facts.remote&&!facts.privateMedia&&!facts.prices,label+' '+route.path+' safe public boundary');
            if(route.membershipNames!==undefined){
                const expectedColumns=width<=600?1:(width<=900?2:3);
                check(facts.membershipCount===1
                    &&JSON.stringify(facts.membershipNames)===JSON.stringify(route.membershipNames)
                    &&facts.membershipEmpty===(route.membershipNames.length===0),
                    label+' '+route.path+' exact core-owned public membership snapshot');
                check(facts.membershipGeometry?.insideViewport&&facts.membershipGeometry.cardsBounded
                    &&facts.membershipGeometry.cardsSeparate
                    &&(route.page==='home'?facts.membershipGeometry.usesComponentContent
                        :facts.membershipGeometry.usesOwnerBody)
                    &&(route.membershipNames.length===0||(facts.membershipGeometry.columns===expectedColumns
                        &&facts.membershipGeometry.minimumCardWidth>=210
                        &&facts.membershipGeometry.maximumTitleLines<=2)),
                    label+' '+route.path+' responsive membership grid geometry');
            }else check(facts.membershipCount===0,label+' '+route.path+' membership data stays route-scoped');
            if(route.teaser!==undefined){
                const maximumColumns=width<=600?1:(width<=900?2:3);
                const expectedColumns=route.page==='home'
                    ?Math.min(maximumColumns,facts.teaserGeometry?.cardCount||0):maximumColumns;
                check(facts.teaserCount===1&&facts.teaserTitle===route.teaser.title&&!facts.teaserEmpty
                    &&facts.teaserGeometry?.section===route.teaser.section,
                    label+' '+route.path+' exact core-owned public teaser snapshot');
                check(facts.teaserGeometry?.insideViewport&&facts.teaserGeometry.cardsBounded
                    &&(route.page==='home'?facts.teaserGeometry.usesComponentContent
                        :facts.teaserGeometry.usesOwnerBody)
                    &&facts.teaserGeometry.columns===expectedColumns
                    &&facts.teaserGeometry.minimumCardWidth>=190&&facts.teaserGeometry.maximumTitleLines<=3
                    &&facts.teaserGeometry.headingTokenBound&&facts.teaserGeometry.textContrast,
                    label+' '+route.path+' responsive public teaser grid geometry '+JSON.stringify(facts.teaserGeometry));
            }else check(facts.teaserCount===0,label+' '+route.path+' teaser data stays route-scoped');
            if(route.videoFeature!==undefined){
                check(facts.videoFeatureCount===1&&facts.videoFeatureTitle===route.videoFeature.title,
                    label+' '+route.path+' exact core-owned featured video snapshot');
            }else check(facts.videoFeatureCount===0,label+' '+route.path+' featured video stays route-scoped');
            if(route.catalog!==undefined){
                const expectedColumns=width<=560?1:(width<=820?2:3);
                check(facts.catalogCount===1&&facts.catalogTitle===route.catalog.title&&!facts.catalogEmpty
                    &&facts.catalogGeometry?.section===route.catalog.section,
                    label+' '+route.path+' exact core-owned public catalog snapshot');
                check(facts.catalogGeometry?.insideViewport&&facts.catalogGeometry.cardsBounded
                    &&facts.catalogGeometry.usesOwnerBody&&facts.catalogGeometry.columns===expectedColumns
                    &&facts.catalogGeometry.minimumCardWidth>=190&&facts.catalogGeometry.controls
                    &&facts.catalogGeometry.textContrast,
                    label+' '+route.path+' responsive accessible public catalog geometry '+JSON.stringify(facts.catalogGeometry));
            }else if(route.catalogs!==undefined){
                check(facts.catalogCount===route.catalogs.length
                    &&JSON.stringify(facts.catalogs)===JSON.stringify(route.catalogs),
                    label+' '+route.path+' exact ordered core-owned home catalog snapshots');
            }else check(facts.catalogCount===0,label+' '+route.path+' catalog data stays route-scoped');
            check(!facts.overflow,label+' '+route.path+' no horizontal document overflow');
            if(process.env.AC_BROWSER_ARTIFACT_DIR&&['/p/galleries','/p/videos','/p/about','/p/updates',
                '/p/membership','/p/contact','/p/privacy'].includes(route.path)){
                const screenshot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,fromSurface:true});
                mkdirSync(process.env.AC_BROWSER_ARTIFACT_DIR,{recursive:true});
                writeFileSync(join(process.env.AC_BROWSER_ARTIFACT_DIR,
                    'adult-core-beta12-section-art-'+input.artifactPrefix+'-'+route.page+'-'+label+'.png'),Buffer.from(screenshot.data,'base64'));
            }
        }
    }
    console.log('Installed v2 section-art Chromium: '+checks+' checks.');
}finally{
    if(ws)ws.close();
    const kill=signal=>{if(browser.pid){try{process.kill(-browser.pid,signal);}catch(error){if(error.code!=='ESRCH')throw error;}}};
    kill('SIGTERM');
    for(let i=0;i<30&&browser.exitCode===null&&browser.signalCode===null;i++)await delay(100);
    kill('SIGKILL');
    if(browser.pid&&browser.exitCode===null&&browser.signalCode===null)await new Promise(resolve=>browser.once('exit',resolve));
    for(let i=0;i<5;i++){try{rmSync(profile,{recursive:true,force:true});break;}catch(error){if(i===4)throw error;await delay(200);}}
}
