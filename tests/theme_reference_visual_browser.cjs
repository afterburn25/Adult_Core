const fs=require('fs');
const path=require('path');
let chromium;
try {({chromium}=require('playwright'));} catch (_) {({chromium}=require('playwright-core'));}

(async()=>{
  const url=process.env.ADULT_CORE_THEME_REFERENCE_URL;
  const output=process.env.ADULT_CORE_THEME_REFERENCE_OUTPUT;
  if(!url||!output)throw new Error('Theme reference URL and output directory are required.');
  fs.mkdirSync(output,{recursive:true});
  const launch={headless:true};
  if(process.env.ADULT_CORE_BROWSER_PATH)launch.executablePath=process.env.ADULT_CORE_BROWSER_PATH;
  const browser=await chromium.launch(launch);
  try{
    const themes={
      'midnight-luxury':['hero','gallery-collections','membership-comparison','biography','update-journal'],
      'red-velvet':['hero','gallery-collections','biography','membership-comparison','video-collections'],
      'neon-nights':['hero','video-collections','gallery-collections','membership-comparison','biography'],
      'pink-obsession':['hero','gallery-collections','update-journal','biography','membership-comparison'],
      'monochrome':['hero','gallery-collections','video-collections','biography','membership-comparison'],
      'cyber-afterdark':['hero','video-feature','video-collections','biography','membership-comparison'],
    };
    const wideHeroRatios={
      'midnight-luxury':1.12/.88,
      'red-velvet':.95/1.05,
      'pink-obsession':.85/1.15,
      'monochrome':.72/1.28,
      'cyber-afterdark':.88/1.12,
    };
    for(const [theme,expected] of Object.entries(themes)){
      for(const [name,viewport] of Object.entries({desktop:{width:1440,height:1000},intermediate:{width:1200,height:1100},tablet:{width:820,height:1180},mobile:{width:390,height:844}})){
        const page=await browser.newPage({viewport,deviceScaleFactor:1});
        await page.goto(`${url}?theme=${encodeURIComponent(theme)}`,{waitUntil:'networkidle'});
        const sections=await page.locator('[data-theme-component]').evaluateAll(nodes=>nodes.map(node=>node.dataset.themeComponent));
        if(JSON.stringify(sections)!==JSON.stringify(expected))throw new Error(`${theme} ${name} section order mismatch: ${sections}`);
        if(expected.includes('gallery-collections')&&await page.locator('[data-public-catalog="galleries"]').count()!==1)throw new Error(`${theme} ${name} gallery projection missing.`);
        if(expected.some(component=>component.startsWith('video-'))&&await page.locator('[data-public-catalog="videos"],[data-public-video-feature]').count()<1)throw new Error(`${theme} ${name} video projection missing.`);
        if(await page.locator('[data-public-membership-options]').count()!==1)throw new Error(`${theme} ${name} membership projection missing.`);
        const membershipColumns=await page.locator('.public-membership-grid').evaluate(node=>
          getComputedStyle(node).gridTemplateColumns.split(' ').filter(Boolean).length);
        const expectedMembershipColumns=['desktop','intermediate'].includes(name)?3:(name==='tablet'?2:1);
        if(membershipColumns!==expectedMembershipColumns)
          throw new Error(`${theme} ${name} membership columns drifted: ${membershipColumns}`);
        if(await page.locator('[data-theme-home-biography]').count()!==1)throw new Error(`${theme} ${name} biography projection missing.`);
        if(expected.includes('update-journal')&&await page.locator('[data-public-teaser-snapshot="updates"]').count()!==1)throw new Error(`${theme} ${name} updates projection missing.`);
        if(await page.locator('[data-theme-role="hero_cutout_primary"]').count()!==1)throw new Error(`${theme} ${name} hero cutout missing.`);
        if(await page.locator('[data-theme-role="about_cutout"]').count()!==1)throw new Error(`${theme} ${name} about cutout missing.`);
        for(const role of ['hero_cutout_primary','about_cutout']){
          const image=page.locator(`[data-theme-role="${role}"]`);
          await image.scrollIntoViewIfNeeded();
          await image.evaluate(node=>node.decode?.().catch(()=>undefined));
          const loaded=await image.evaluate(node=>node.complete&&node.naturalWidth>0);
          if(!loaded)throw new Error(`${theme} ${name} ${role} bytes did not load.`);
        }
        const metrics=await page.evaluate(()=>({scrollWidth:document.documentElement.scrollWidth,clientWidth:document.documentElement.clientWidth}));
        if(metrics.scrollWidth>metrics.clientWidth+1)throw new Error(`${theme} ${name} horizontal overflow: ${JSON.stringify(metrics)}`);
        const heroRail=await page.locator('.theme-v2-component-hero .theme-composition-rail').evaluate(node=>{
          const style=getComputedStyle(node);return {display:style.display,visibility:style.visibility,
            width:node.offsetWidth,height:node.offsetHeight};
        });
        if(heroRail.display!=='grid'||heroRail.visibility!=='hidden'||heroRail.width<1||heroRail.height<1)
          throw new Error(`${theme} ${name} hidden hero structure collapsed: ${JSON.stringify(heroRail)}`);
        const heroColumns=await page.locator('.theme-v2-component-hero > .theme-v2-section-content').evaluate(node=>
          getComputedStyle(node).gridTemplateColumns.split(' ').filter(Boolean).map(Number.parseFloat));
        if(name==='tablet'||name==='mobile'||theme==='neon-nights'){
          if(heroColumns.length!==1)throw new Error(`${theme} ${name} hero did not stack: ${JSON.stringify(heroColumns)}`);
        }else{
          const ratio=wideHeroRatios[theme];
          if(heroColumns.length!==2||!ratio||Math.abs(heroColumns[0]/heroColumns[1]-ratio)>.02)
            throw new Error(`${theme} ${name} hero ratio drifted: ${JSON.stringify(heroColumns)}`);
        }
        const body=await page.locator('body').innerText();
        for(const forbidden of ['$9.99','checkout','private_url','player_url']){
          if(body.includes(forbidden))throw new Error(`${theme} ${name} contains forbidden commercial/private fixture data.`);
        }
        await page.screenshot({path:path.join(output,`${theme}-reference-fidelity-${name}.png`),fullPage:true});
        await page.close();
      }
    }
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
