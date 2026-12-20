<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Design\DesignImages;
use AdultCore\Design\DesignSchema;
use AdultCore\Design\HighlightSchema;
use AdultCore\Design\CutoutPlacement;
use AdultCore\Design\ThemeCatalog;
use AdultCore\Design\ThemeStarterLayouts;
use AdultCore\Design\BrandStylePresets;
use AdultCore\Design\GlobalColors;
use AdultCore\Design\GlobalTextStyles;
use AdultCore\UI\Layout;

$checks=0;
function designCheck(bool $truth, string $reason): void {
    global $checks;
    if (!$truth) throw new RuntimeException('Design test: ' . $reason);
    $checks++;
}

designCheck(count(ThemeCatalog::THEMES) === 4,'Four distinct layout presets');
designCheck(array_keys(ThemeCatalog::THEMES) === ['noir-gold','velvet-plum','midnight-teal','rose-ivory'],'Original four keys unchanged, without duplicates');
designCheck(array_keys(ThemeStarterLayouts::STARTERS)===array_keys(ThemeCatalog::THEMES),
    'Professional starters pair one-to-one with the original themes');
$starterSignatures=[];
foreach (ThemeStarterLayouts::all() as $starterId=>$starter) {
    $starterLayout=ThemeStarterLayouts::layout($starterId);
    designCheck($starter['layout']===$starterLayout&&count($starterLayout['rows'])===4,
        'Professional starter is canonical and provides a complete four-band page');
    designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($starterLayout)===[],
        'Professional starter is useful before any design image is uploaded');
    $starterMarkup=\AdultCore\Design\VisualLayoutRenderer::render($starterLayout);
    designCheck(str_contains($starterMarkup,'class="structured-layout ')
        &&!str_contains($starterMarkup,'<script')&&!str_contains($starterMarkup,'/design/asset/'),
        'Professional starter renders through the safe structured renderer without asset routes');
    designCheck(trim($starter['name'])!==''&&trim($starter['description'])!==''&&trim($starter['best_for'])!=='',
        'Professional starter includes visible selection guidance');
    $starterSignatures[]=json_encode($starterLayout,JSON_THROW_ON_ERROR);
}
designCheck(count(array_unique($starterSignatures))===4,'Professional starters have four distinct compositions');
try {
    ThemeStarterLayouts::layout('untrusted-layout');
    throw new RuntimeException('Unknown professional starter accepted.');
} catch (RuntimeException $e) {
    designCheck($e->getMessage()!=='Unknown professional starter accepted.','Unknown professional starter rejected');
}
designCheck(array_keys(BrandStylePresets::PRESETS)===array_keys(ThemeCatalog::THEMES),
    'Brand style recipes pair one-to-one with the original themes');
$brandSignatures=[];
foreach (BrandStylePresets::all() as $brandId=>$brand) {
    $values=BrandStylePresets::values($brandId);
    designCheck($values['colors']===GlobalColors::validate($brand['colors'])
        &&$values['text_styles']===GlobalTextStyles::validate($brand['text_styles']),
        'Brand recipe reuses strict global palette and typography validation');
    designCheck($values['colors']['surface']!==$values['colors']['text']
        &&$values['text_styles']['body']['color']!=='inherit'
        &&$values['text_styles']['heading']['color']!=='inherit',
        'Brand recipe defines an intentional foreground and surface system');
    $brandSignatures[]=json_encode($values,JSON_THROW_ON_ERROR);
}
designCheck(count(array_unique($brandSignatures))===4,'Brand style recipes provide four distinct coordinated systems');
try {
    BrandStylePresets::values('untrusted-brand');
    throw new RuntimeException('Unknown brand recipe accepted.');
} catch (RuntimeException $e) {
    designCheck($e->getMessage()!=='Unknown brand recipe accepted.','Unknown brand recipe rejected');
}
designCheck(DesignSchema::VERSION==='m11_visual_design_v1','Original design schema remains stable');
designCheck(CutoutPlacement::VERSION==='m12_cutout_placement_v1','Additive placement schema');
designCheck(HighlightSchema::VERSION==='m18_home_highlights_v1','Additive safe homepage cards schema');
designCheck(count(HighlightSchema::defaults())===3,'Three safe default homepage info cards');
$cards=HighlightSchema::validate([
    ['title'=>'Only <welcome>','body'=>'Safe & plain informational text'],
    ['title'=>'Local <owners>','body'=>'Independent website design'],
    ['title'=>'Members','body'=>'No automatic media grant'],
]);
$rendered=Layout::site('Welcome','Text',[], 'Local Studio',true,['highlights'=>$cards]);
designCheck(str_contains($rendered,'Only &lt;welcome&gt;')
    && str_contains($rendered,'Safe &amp; plain')
    && !str_contains($rendered,'Only <welcome>'),'Homepage cards are always escaped');
foreach ([
    [['title'=>'Only one','body'=>'Missing two']],
    [['title'=>'','body'=>'Valid'],['title'=>'A','body'=>'B'],['title'=>'C','body'=>'D']],
    [['title'=>"Line\nBreak",'body'=>'Valid'],['title'=>'A','body'=>'B'],['title'=>'C','body'=>'D']],
    [['title'=>'Ending'."\0",'body'=>'Valid'],['title'=>'A','body'=>'B'],['title'=>'C','body'=>'D']],
    [['title'=>'Valid','body'=>'Ending'."\0"],['title'=>'A','body'=>'B'],['title'=>'C','body'=>'D']],
] as $invalidCards) {
    try {
        HighlightSchema::validate($invalidCards);
        throw new RuntimeException('Unsafe home cards accepted.');
    } catch (RuntimeException $e) {
        designCheck($e->getMessage()!=='Unsafe home cards accepted.','Invalid cards rejected');
    }
}
designCheck(CutoutPlacement::defaults() === ['cutout_x'=>50,'cutout_y'=>50,'cutout_width'=>80], 'Safe default placement values');
foreach ([['0','0','20'],['100','100','100'],['23','68','62']] as $coords) {
    $value=CutoutPlacement::validate(...$coords);
    designCheck($value['cutout_x']===(int)$coords[0] && $value['cutout_width']===(int)$coords[2], 'Valid cutout placement accepted');
}
foreach ([['-1','50','80'],['50','101','80'],['50','50','19'],['50','50','101'],
    ['50px','50','80'],['50','50','80%;body{display:none}'],['1e2','50','80'],['50','50','80.1'],['00','50','80']] as $coords) {
    try { CutoutPlacement::validate(...$coords); throw new RuntimeException('Unsafe cutout placement accepted.'); }
    catch (RuntimeException $e) { designCheck($e->getMessage() !== 'Unsafe cutout placement accepted.', 'Invalid coordinate or CSS injection refused'); }
}
foreach (ThemeCatalog::THEMES as $key=>$theme) {
    ThemeCatalog::validate($key,$theme['accent'],'right','large');
    designCheck(true,'Theme preset accepted');
    designCheck(count($theme['swatches'])===3,'Each theme declares palette');
}
foreach ([['evil','#ffffff','right','large'], ['noir-gold','red','right','large'],
        ['noir-gold','#fff;body{display:none}','right','large'],
        ['noir-gold','#d9ae75','center','large'],
        ['noir-gold','#d9ae75','right','huge']] as $data) {
    try { ThemeCatalog::validate(...$data); throw new RuntimeException('Rejected unsafe design was accepted.'); }
    catch (RuntimeException $e) { designCheck($e->getMessage() !== 'Rejected unsafe design was accepted.','Unsafe theme rejected'); }
}
$design=['theme_key'=>'midnight-teal','accent_color'=>'#ffffff','image_side'=>'left','image_size'=>'medium','public_asset_id'=>12];
$html = Layout::site('A <title>','B & body',[], 'Cutout Studio',true,$design);
designCheck(str_contains($html,'theme-midnight-teal image-left image-size-medium'),'Layout receives safe preset classes');
designCheck(str_contains($html,'src="/design/asset/12"'),'Public-approved image uses checked dynamic route');
designCheck(str_contains($html,'class="cutout-positioner"'),'Published frontend wraps cutout for live placement');
designCheck(str_contains($html,'&lt;title&gt;')&&!str_contains($html,'<title>A <title>'),'Visual text remains HTML-escaped');
designCheck(str_contains($html,'/design.css'),'Validated CSS route included');
designCheck(str_contains(Layout::admin('Studio','Body','/admin/design'), 'href="/admin/design" aria-current="page"'), 'Admin studio navigation active');
$bad = Layout::site('ok','body',[], 'Good',true,['theme_key'=>'evil" onclick="alert(1)','image_side'=>'center','image_size'=>'xxx','public_asset_id'=>0]);
designCheck(str_contains($bad,'theme-noir-gold image-right image-size-large'),'Unsafe theme input falls back');
$test = tempnam(sys_get_temp_dir(),'ac-design-test-');
file_put_contents($test, 'not an image');
try { DesignImages::inspect($test); throw new RuntimeException('Fake image accepted.'); }
catch (RuntimeException $e) { designCheck($e->getMessage() !== 'Fake image accepted.','Reject non-image'); }
file_put_contents($test,str_repeat('a',DesignImages::MAX_BYTES+1));
try { DesignImages::inspect($test); throw new RuntimeException('Large image accepted.'); }
catch (RuntimeException $e) { designCheck($e->getMessage() !== 'Large image accepted.','Reject oversized upload'); }
// Public decorative assets must not retain private location/creator notes,
// even when the administrator initially keeps them in private preview.
$cleanPng=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGO4p2gOAAMXATf6OqxSAAAAAElFTkSuQmCC',true);
if (!is_string($cleanPng)) throw new RuntimeException('Disposable design PNG missing.');
file_put_contents($test, $cleanPng);
designCheck(DesignImages::inspect($test)['mime']==='image/png','Metadata-free design PNG accepted');
$metadata='GPSComment=private';
$tag='tEXt';
$chunk=pack('N',strlen($metadata)).$tag.$metadata.hex2bin(hash('crc32b',$tag.$metadata));
file_put_contents($test, substr($cleanPng,0,33).$chunk.substr($cleanPng,33));
try { DesignImages::inspect($test); throw new RuntimeException('Design PNG metadata accepted.'); }
catch (RuntimeException $e) { designCheck($e->getMessage() !== 'Design PNG metadata accepted.','Design studio refuses private PNG metadata'); }
// Legacy assets uploaded before intake screening are blocked on HTTP delivery
// rather than trusting an old "public safe" database flag.
$cleanStored = tempnam(sys_get_temp_dir(), 'adult-design-delivery-');
if ($cleanStored === false) throw new RuntimeException('Missing delivery fixture path.');
file_put_contents($cleanStored, $cleanPng);
designCheck(DesignImages::safeToServe($cleanStored,'image/png',strlen($cleanPng)),
    'Metadata-free legacy PNG can still be delivered');
designCheck(!DesignImages::safeToServe($cleanStored,'image/jpeg',strlen($cleanPng)),
    'Legacy asset cannot be served with forged MIME');
designCheck(!DesignImages::safeToServe($cleanStored,'image/png',strlen($cleanPng)+1),
    'Legacy asset cannot bypass stored byte length');
file_put_contents($cleanStored, substr($cleanPng,0,33).$chunk.substr($cleanPng,33));
designCheck(!DesignImages::safeToServe($cleanStored,'image/png',strlen($cleanPng)+strlen($chunk)),
    'Legacy location/text-bearing PNG is denied at serve time');
unlink($cleanStored);
// Retirement evidence preserves exact bytes, uses the existing backup path
// contract and rejects unsafe topology. It never serves, moves or deletes.
$custodyRoot=sys_get_temp_dir().'/ac-design-custody-'.bin2hex(random_bytes(12));
$custodyStorage=$custodyRoot.'/storage';$custodyDir=$custodyStorage.'/design-assets';
mkdir($custodyRoot,0700);mkdir($custodyStorage,0700);mkdir($custodyDir,0700);
$custodyName=str_repeat('a',40).'.png';$custodyPath=$custodyDir.'/'.$custodyName;
$custodyAsset=['filename'=>$custodyName,'mime'=>'image/png','byte_size'=>strlen($cleanPng)];
file_put_contents($custodyPath,$cleanPng);chmod($custodyPath,0600);
$custody=new \AdultCore\Design\DesignImageFileCustody($custodyRoot);
$custodyRefuse=static function(array $row)use($custody):bool {
    try {$custody->inspect($row);return false;} catch (RuntimeException) {return true;}
};
try {
    designCheck($custody->inspect($custodyAsset)===['relative_path'=>'storage/design-assets/'.$custodyName,
        'bytes'=>strlen($cleanPng),'sha256'=>hash('sha256',$cleanPng)]
        &&file_get_contents($custodyPath)===$cleanPng,'Retirement custody returns exact backup-compatible digest without mutation');
    designCheck($custodyRefuse(array_replace($custodyAsset,['filename'=>'../escape.png']))
        &&$custodyRefuse(array_replace($custodyAsset,['mime'=>'image/jpeg']))
        &&$custodyRefuse(array_replace($custodyAsset,['byte_size'=>strlen($cleanPng)+1])),
        'Retirement custody refuses traversal, extension mismatch and length mismatch');
    chmod($custodyPath,0644);
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses non-private file permissions');
    chmod($custodyPath,0600);
    chmod($custodyDir,0755);
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses non-private directory permissions');
    chmod($custodyDir,0700);
    if (!link($custodyPath,$custodyDir.'/alias.png')) throw new RuntimeException('Hardlink fixture unavailable.');
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses multiply linked bytes');
    unlink($custodyDir.'/alias.png');
    rename($custodyPath,$custodyDir.'/target.png');
    if (!symlink($custodyDir.'/target.png',$custodyPath)) throw new RuntimeException('Symlink fixture unavailable.');
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses symlinked image');
    unlink($custodyPath);rename($custodyDir.'/target.png',$custodyPath);
    rename($custodyDir,$custodyStorage.'/target-dir');
    if (!symlink($custodyStorage.'/target-dir',$custodyDir)) throw new RuntimeException('Directory link fixture unavailable.');
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses symlinked asset directory');
    unlink($custodyDir);rename($custodyStorage.'/target-dir',$custodyDir);
    unlink($custodyPath);
    designCheck($custodyRefuse($custodyAsset),'Retirement custody refuses missing bytes');
} finally {
    @unlink($custodyDir.'/alias.png');@unlink($custodyPath);@unlink($custodyDir.'/target.png');
    if (is_link($custodyDir)) unlink($custodyDir);
    @unlink($custodyStorage.'/target-dir/'.$custodyName);@rmdir($custodyStorage.'/target-dir');
    @rmdir($custodyDir);@rmdir($custodyStorage);@rmdir($custodyRoot);
}
unlink($test);
$css=file_get_contents(dirname(__DIR__).'/public/assets/style.css');
designCheck(is_string($css)&&str_contains($css,'.theme-rose-ivory')&&str_contains($css,'.theme-velvet-plum'),'Built-in layout CSS exists');
$js=file_get_contents(dirname(__DIR__).'/public/assets/design-editor.js');
designCheck(is_string($js)&&str_contains($js,'field.value')&&str_contains($js,'node.innerText'),'Live text input sync uses plain text');
designCheck(str_contains($js,'preview-highlight-')&&str_contains($js,'preview.textContent=field.value'),
    'Homepage information-card preview syncs as inert text, never executable HTML');
designCheck(str_contains($js,'setPointerCapture') && str_contains($js,'pointermove') && str_contains($js,'pointercancel'), 'Pointer capture supports dragging and cancel');
designCheck(str_contains($js,'cutout-resize-handle') && str_contains($js,'cutout-move-handle') && str_contains($js,'keydown'), 'Visible resize/drag handles and keyboard support');
designCheck(str_contains($js,'--cutout-x') && str_contains($js,'--cutout-y') && str_contains($js,'--cutout-width'), 'Preview uses the same CSS variables as public renderer');
designCheck(str_contains($js, 'Add your cutout photo') && str_contains($css, 'studio-preview-placeholder'), 'Empty hero prompts for user cutout without adding stock photos');
$source = file_get_contents(dirname(__DIR__) . '/src/Http/DesignController.php');
designCheck(str_contains((string)$source, 'No cutout — keep theme background'), 'No-cutout option preserves preset styling');
designCheck(str_contains((string)$source,'cutout-placement-controls') && str_contains((string)$source,'cutout_width'), 'Form declares explicit editor placement controls');
designCheck(str_contains((string)$source,'PageHistorySchema::installed'),
    'Design Studio refuses writes before transactional private page-history migration');
$studioCSS=(string)file_get_contents(dirname(__DIR__).'/public/assets/style.css');
$builder=(string)file_get_contents(dirname(__DIR__).'/public/assets/visual-layout-editor.js');
designCheck(str_contains((string)$source,'ThemeStarterLayouts::all()')
    &&str_contains((string)$source,'data-starter-layout')
    &&str_contains((string)$source,'Loading one replaces only the unsaved builder canvas'),
    'Professional starter chooser is integrated into the installed private builder');
designCheck(str_contains((string)$builder,'function applyStarterLayout')
    &&str_contains((string)$builder,"window.confirm('Replace the current unsaved canvas")
    &&str_contains((string)$builder,"doc=clone(starter)")
    &&str_contains((string)$builder,'autoToggle.checked=false'),
    'Starter replacement is explicit, undoable and cannot silently autosave');
designCheck(str_contains($studioCSS,'.theme-starter-grid')
    &&str_contains($studioCSS,'.theme-starter-midnight-teal')
    &&str_contains($studioCSS,'.theme-starter-rose-ivory'),
    'Professional starter cards have responsive theme-specific previews');
designCheck(str_contains((string)$source,"design_action']??null)==='brand_style_apply'")
    &&str_contains((string)$source,'confirm_brand_style')
    &&str_contains((string)$source,'BrandStylePresets::all()')
    &&str_contains((string)$source,'Published snapshots remain independent.'),
    'Brand recipes are integrated as confirmed private-draft actions');
designCheck(str_contains($studioCSS,'.brand-style-grid')
    &&str_contains($studioCSS,'.brand-style-midnight-teal')
    &&str_contains($studioCSS,'.brand-style-rose-ivory')
    &&str_contains($studioCSS,'.brand-style-swatch-accent'),
    'Brand recipe gallery has responsive theme-specific previews and palette swatches');
designCheck(str_contains($studioCSS,'.cutout-positioner') && str_contains($studioCSS,'touch-action:none'), 'Cutout image placement is styled for touch input');

$layout=['version'=>1,'rows'=>[['columns'=>[
    ['width'=>7,'elements'=>[['type'=>'text','text'=>'<b>Plain text</b>','size'=>32,'align'=>'left']]],
    ['width'=>5,'elements'=>[['type'=>'image','asset_id'=>42,'width'=>80,'alt'=>'Sample'],['type'=>'spacer','height'=>20]]],
],'gap'=>16]]];
$layoutClass=\AdultCore\Design\VisualLayout::class;
$usageTheme=['schema'=>\AdultCore\Theme\ThemeCustomization::SCHEMA,'theme_id'=>'retired-theme','slots'=>[
    'backgrounds'=>[['source'=>['kind'=>'design','asset_id'=>42]],['source'=>['kind'=>'package','asset'=>'example.webp']]],
    'cutouts'=>[['source'=>['kind'=>'none']],['source'=>['kind'=>'design','asset_id'=>42]],['source'=>['kind'=>'design','asset_id'=>99]]],
]];
designCheck(\AdultCore\Design\DesignImageUsage::retainedThemeIds(json_encode($usageTheme,JSON_THROW_ON_ERROR),'retired-theme')===[42,99],
    'Advisory theme usage includes retained local IDs without an installed package');
$usageTheme['slots']['cutouts'][1]['source']['asset_id']='42';
$usageRejected=false;
try {\AdultCore\Design\DesignImageUsage::retainedThemeIds(json_encode($usageTheme,JSON_THROW_ON_ERROR),'retired-theme');}
catch (RuntimeException) {$usageRejected=true;}
designCheck($usageRejected,'Corrupt retained theme reference cannot produce a complete negative usage scan');
$usageTheme['slots']['cutouts'][1]['source']['asset_id']=42;
foreach ([
    ['kind'=>'none','asset_id'=>42],
    ['kind'=>'package','asset'=>'example.webp','asset_id'=>42],
    ['kind'=>'package'],
    ['kind'=>'package','asset'=>''],
    ['kind'=>'design','asset_id'=>42,'asset'=>'example.webp'],
] as $invalidSource) {
    $invalidUsage=$usageTheme;
    $invalidUsage['slots']['cutouts'][1]['source']=$invalidSource;
    $usageRejected=false;
    try {\AdultCore\Design\DesignImageUsage::retainedThemeIds(json_encode($invalidUsage,JSON_THROW_ON_ERROR),'retired-theme');}
    catch (RuntimeException) {$usageRejected=true;}
    designCheck($usageRejected,'Contradictory retained theme source fields fail closed');
}
$invalidUsage=$usageTheme;$invalidUsage['asset_id']=42;$usageRejected=false;
try {\AdultCore\Design\DesignImageUsage::retainedThemeIds(json_encode($invalidUsage,JSON_THROW_ON_ERROR),'retired-theme');}
catch (RuntimeException) {$usageRejected=true;}
designCheck($usageRejected,'Unexpected theme inventory root fields fail closed');
designCheck(\AdultCore\Design\DesignImageUsage::retainedThemeIds(
    json_encode(\AdultCore\Theme\ThemeCustomization::empty('retired-theme'),JSON_THROW_ON_ERROR),'retired-theme')===[],
    'Canonical empty retained theme remains readable');
designCheck($layoutClass::decode(json_encode($layout,JSON_THROW_ON_ERROR))===$layout,'Structured layout round trip');
designCheck($layoutClass::validate($layoutClass::empty())===['version'=>1,'rows'=>[]],'Empty layout accepted');
$badLayouts=[];
$bad=$layout;$bad['rows'][0]['columns'][1]['width']=6;$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['gap']='16px';$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['columns'][0]['elements'][0]['align']='left;display:none';$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['columns'][0]['elements'][0]['html']='<script>alert(1)</script>';$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['columns'][1]['elements'][0]['asset_id']=0;$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['columns'][1]['elements'][0]['width']=101;$badLayouts[]=$bad;
$bad=$layout;$bad['rows'][0]['columns'][1]['elements'][0]['src']='https://example.invalid';$badLayouts[]=$bad;
$bad=$layout;$bad['rows']=array_fill(0,31,$layout['rows'][0]);$badLayouts[]=$bad;
$bad=$layout;$bad['version']=2;$badLayouts[]=$bad;
foreach($badLayouts as $bad){
    $rejected=false;
    try{$layoutClass::validate($bad);}catch(RuntimeException){$rejected=true;}
    designCheck($rejected,'Invalid structured layout refused');
}
foreach(['{broken',str_repeat(' ',131073)] as $raw){
    $rejected=false;
    try{$layoutClass::decode($raw);}catch(RuntimeException){$rejected=true;}
    designCheck($rejected,'Malformed or oversized layout refused');
}
designCheck(str_contains($builder,'visual-clean-preview')&&str_contains($builder,'data-preview-size')
    &&str_contains($builder,'textContent=text')&&!str_contains($builder,'innerHTML'),
    'Private preview uses inert DOM text and device controls');
designCheck(str_contains($builder,"'/admin/design/asset/'")&&str_contains($source,'data-layout-json')
    &&str_contains($source,'layout_draft'),'Private preview and authenticated draft interface are wired');


$renderer=\AdultCore\Design\VisualLayoutRenderer::class;
$markup=$renderer::render($layout);
designCheck(str_contains($markup,'&lt;b&gt;Plain text&lt;/b&gt;')&&!str_contains($markup,'<b>Plain text</b>'),'Structured text is escaped');
designCheck(!str_contains($markup,'/design/asset/42'),'Renderer excludes images without independent public authorization');
$markup=$renderer::render($layout,[42]);
designCheck(str_contains($markup,'src="/design/asset/42"')&&str_contains($markup,'vl-width-80'),'Authorized decorative asset uses bounded size and existing delivery route');
designCheck(str_contains($markup,'vl-col-7')&&str_contains($markup,'vl-col-5')&&str_contains($markup,'vl-gap-16')&&str_contains($markup,'vl-height-20'),'Structured dimensions are mapped to fixed CSS classes');
designCheck(!str_contains($markup,'style=')&&!str_contains($markup,'<script'),'Renderer compatible with strict content security policy');
$escaped=$layout;$escaped['rows'][0]['columns'][1]['elements'][0]['alt']='" onerror="alert(1)';
$markup=$renderer::render($escaped,[42]);
designCheck(str_contains($markup,'&quot; onerror=&quot;alert(1)')&&!str_contains($markup,'alt="" onerror='),'Image alternative text cannot escape the attribute');
designCheck(str_contains($studioCSS,'.vl-gap-64{gap:64px}')&&str_contains($studioCSS,'.vl-font-96{font-size:96px}')
    &&str_contains($studioCSS,'.vl-width-100{width:100%}')&&str_contains($studioCSS,'.vl-height-160{height:160px}'),'Maximum validated dimensions have matching style rules');

designCheck(str_contains($builder,'function duplicateRow')&&str_contains($builder,'function duplicateElement')
    &&str_contains($builder,'elementCount()'),'Duplication honors layout element limits');
designCheck(str_contains($builder,'Move element to another column')&&str_contains($builder,'target.elements.length<capacity(target)'),
    'Keyboard-accessible cross-column movement checks destination capacity');
designCheck(str_contains($builder,'Invalid or oversized image description')&&str_contains($builder,'TextEncoder'),
    'Editor validates image descriptions by UTF-8 byte length');

$styled=$layout;
$styled['rows'][0]['background']='burgundy';
$styled['rows'][0]['padding']=24;
$styled['rows'][0]['columns'][0]['elements'][0]['font']='serif';
$styled['rows'][0]['columns'][0]['elements'][0]['color']='gold';
$styled['rows'][0]['columns'][0]['elements'][0]['weight']='bold';
designCheck($layoutClass::decode(json_encode($styled,JSON_THROW_ON_ERROR))===$styled,'Optional appearance settings survive round trip');
$markup=$renderer::render($styled);
designCheck(str_contains($markup,'vl-bg-burgundy vl-pad-24')&&str_contains($markup,'vl-family-serif vl-color-gold vl-weight-bold'),
    'Validated styles reach the server renderer');
$invalidStyles=[];
$bad=$styled;$bad['rows'][0]['background']='url(https://example.invalid)';$invalidStyles[]=$bad;
$bad=$styled;$bad['rows'][0]['padding']=65;$invalidStyles[]=$bad;
$bad=$styled;$bad['rows'][0]['columns'][0]['elements'][0]['font']='serif onclick=alert(1)';$invalidStyles[]=$bad;
$bad=$styled;$bad['rows'][0]['columns'][0]['elements'][0]['color']=null;$invalidStyles[]=$bad;
$bad=$styled;$bad['rows'][0]['columns'][0]['elements'][0]['weight']='900';$invalidStyles[]=$bad;
foreach($invalidStyles as $bad){
    $rejected=false;
    try{$layoutClass::validate($bad);}catch(RuntimeException){$rejected=true;}
    designCheck($rejected,'Unsafe appearance settings refused');
}
designCheck(str_contains($builder,'function textAppearance')&&str_contains($builder,'function rowAppearance')
    &&str_contains($studioCSS,'.vl-bg-burgundy{')&&str_contains($studioCSS,'.vl-pad-64{padding:64px}'),
    'Appearance controls and styles are shared across editor and preview');

$five=['version'=>1,'rows'=>[['gap'=>16,'columns'=>array_map(static fn($width)=>['width'=>$width,'elements'=>[]],[3,3,2,2,2])]]];
designCheck($layoutClass::validate($five)===$five || $layoutClass::validate($five)['rows'][0]['columns']===$five['rows'][0]['columns'],'Five-column grid uses integer widths totaling twelve');
designCheck(str_contains($builder,'function splitColumn')&&str_contains($builder,'function mergeColumn')
    &&str_contains($builder,'target.width+=source.width')&&str_contains($builder,'target.elements.push(...source.elements)'),
    'Column restructuring preserves width and contents');
designCheck(str_contains($builder,'beforeunload')&&str_contains($builder,'savedSnapshot')&&str_contains($builder,'submitting=true'),
    'Unsaved layout warning does not block intentional save');
designCheck(str_contains($builder,'function insertTemplate')&&str_contains($builder,'doc.rows.push(row)')
    &&str_contains($source,'data-layout-template="intro"')&&str_contains($source,'data-layout-template="three-column"'),
    'Starter sections append editable content without replacing existing rows');

$widgets=$layout;
$widgets['rows'][0]['columns'][0]['elements'][0]['heading']='h2';
$widgets['rows'][0]['columns'][1]['elements'][0]['align']='right';
$widgets['rows'][0]['columns'][1]['elements'][]=['type'=>'divider','width'=>65,'weight'=>4,'color'=>'gold'];
designCheck($layoutClass::decode(json_encode($widgets,JSON_THROW_ON_ERROR))===$widgets,'New widgets and alignment survive layout round trip');
$markup=$renderer::render($widgets,[42]);
designCheck(str_contains($markup,'<h2 class="structured-text')&&str_contains($markup,'</h2>'),'Semantic heading is rendered safely');
designCheck(str_contains($markup,'vl-image-right')&&str_contains($markup,'<hr class="structured-divider vl-width-65 vl-rule-4 vl-color-gold">'),'Image alignment and divider appearance reach renderer');
foreach ([
    ['type'=>'divider','width'=>101,'weight'=>4,'color'=>'gold'],
    ['type'=>'divider','width'=>65,'weight'=>0,'color'=>'gold'],
    ['type'=>'divider','width'=>65,'weight'=>4,'color'=>'red;display:none'],
    ['type'=>'text','text'=>'Heading','size'=>24,'align'=>'left','heading'=>'script'],
    ['type'=>'image','asset_id'=>42,'width'=>80,'alt'=>'Image','align'=>'absolute']
] as $badElement) {
    $bad=$layout;$bad['rows'][0]['columns'][0]['elements']=[$badElement];
    $rejected=false;
    try{$layoutClass::validate($bad);}catch(RuntimeException){$rejected=true;}
    designCheck($rejected,'Unsafe widget configuration refused');
}
designCheck(str_contains($builder,"choiceControl('Image alignment'")&&str_contains($builder,"choiceControl('Text role'")
    &&str_contains($studioCSS,'.vl-rule-8{border-top-width:8px}'),'New widget controls and shared styles are available');

$publicDesign=['visual_layout'=>$widgets,'visual_public_assets'=>[42]];
$customHome=Layout::site('Welcome','Legacy hero text',[],'Local Studio',true,$publicDesign);
designCheck(str_contains($customHome,'class="structured-layout site-container"')
    && !str_contains($customHome,'Legacy hero text') && str_contains($customHome,'src="/design/asset/42"'),
    'Published custom layout replaces fixed hero and information cards');
$normalPage=Layout::site('About','Ordinary page text',[],'Local Studio',false,$publicDesign);
designCheck(str_contains($normalPage,'Ordinary page text')&&!str_contains($normalPage,'class="structured-layout site-container"'),
    'Custom homepage layout does not affect other published pages');
$previewHome=Layout::site('Welcome','Legacy preview text',[],'Local Studio',true,$publicDesign,true);
designCheck(str_contains($previewHome,'Legacy preview text')&&!str_contains($previewHome,'class="structured-layout site-container"'),
    'Existing saved-page preview is not replaced by a public layout snapshot');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($widgets)===[42],
    'Snapshot image IDs are derived exclusively from validated image elements');
designCheck(str_contains($source,'layout_publish')&&str_contains($source,'layout_unpublish')
    &&str_contains($source,'confirm_publication'),'Explicit publication and removal require confirmation');

$individualDesign=['page_visual_layout'=>$widgets,'page_visual_id'=>37,'page_visual_assets'=>[42]];
$individualPage=Layout::site('About','Legacy text',[],'Local Studio',false,$individualDesign,false,'about');
designCheck(str_contains($individualPage,'class="structured-layout site-container"')
    &&str_contains($individualPage,'src="/design/page-asset/37/42"')&&!str_contains($individualPage,'Legacy text'),
    'Individual published pages render page-scoped custom layouts');
designCheck(!str_contains(Layout::site('Home','Legacy home',[],'Local Studio',true,$individualDesign),'src="/design/page-asset/37/42"'),
    'Individual page layout cannot replace homepage');
designCheck(!str_contains(Layout::site('About','Preview text',[],'Local Studio',false,$individualDesign,true,'about'),'src="/design/page-asset/37/42"'),
    'Saved page admin preview remains separate from public layout snapshot');
designCheck(!str_contains($renderer::render($widgets,[],37),'/design/page-asset/37/42'),
    'Page renderer excludes unapproved asset references');
designCheck(str_contains($source,'page_layout_draft')&&str_contains($source,'page_layout_publish')&&str_contains($source,'layoutPageId'),
    'Page-specific draft and publication submissions are explicitly scoped');

$library=\AdultCore\Design\VisualSectionLibrary::class;
designCheck($library::validateName('  My section  ')==='My section'
    &&$library::validateSection($layout['rows'][0])===$layout['rows'][0],'Saved sections use validated single-row copies');
foreach (['',str_repeat('x',81),"bad\nname"] as $name) {
    $rejected=false;
    try {$library::validateName($name);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid reusable section name refused');
}
$largeRow=['columns'=>[['width'=>12,'elements'=>array_fill(0,5,['type'=>'text','text'=>str_repeat('a',4000),'size'=>24,'align'=>'left'])]],'gap'=>16];
$rejected=false;
try {$library::validateSection($largeRow);} catch (RuntimeException) {$rejected=true;}
designCheck($rejected,'Oversized reusable section refused');
designCheck(str_contains($builder,'function insertSavedSection')&&str_contains($source,'data-section-row')
    &&str_contains($source,'section_save')&&str_contains($source,'section_delete'),'Private reusable library controls are connected');
designCheck(str_contains($builder,'drag.palette')&&str_contains($source,'data-palette-type')
    &&str_contains($builder,'addElement(column,type,index)'),'Palette insertion is bounded and uses the selected drop position');
designCheck(str_contains($builder,'visual-workspace-expanded')&&str_contains($builder,"event.key==='Escape'")
    &&str_contains($studioCSS,'.visual-workspace-active'),'Expanded workspace provides an Escape exit');
designCheck(str_contains($source,'data-studio-panel-toggle="components"')
    &&str_contains($source,'data-studio-panel-toggle="layers"')
    &&str_contains($builder,'visual-editor-components')
    &&str_contains($builder,'function updatePanelVisibility')
    &&str_contains($studioCSS,'.visual-components-hidden'),
    'Design Studio provides independently collapsible components and layers/property panels');

designCheck(str_contains($source,'layout_restore')&&str_contains($source,'confirm_restore')
    &&str_contains($source,'Restore as private draft'),'History restore uses an explicit confirmed private action');
designCheck(str_contains($source,'layout_autosave')&&str_contains($source,'autosaveResponse($revision+1)')
    &&str_contains($source,"connect-src 'self'"),'Authenticated editor supports revision-bound same-origin autosave');
designCheck(str_contains($builder,'function scheduleAutosave')&&str_contains($builder,"redirect:'error'")
    &&str_contains($builder,'autoToggle.checked=false')&&str_contains($builder,'savedSnapshot=snapshot'),
    'Autosave is opt-in, debounced, conflict-aware and retains unsaved changes');

$widgetLayout=$layout;
$buttonWidget=['type'=>'button','label'=>'Join <today>','target'=>'/join','variant'=>'outline','align'=>'center'];
$galleryWidget=['type'=>'gallery','items'=>[['asset_id'=>42,'alt'=>'First'],['asset_id'=>99,'alt'=>'Second "photo"']],'columns'=>2,'gap'=>12];
$widgetLayout['rows'][0]['columns'][0]['elements'][]=$buttonWidget;
$widgetLayout['rows'][0]['columns'][1]['elements'][]=$galleryWidget;
designCheck($layoutClass::decode(json_encode($widgetLayout,JSON_THROW_ON_ERROR))===$widgetLayout,'Button and gallery round trip');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($widgetLayout)===[42,99],'Gallery authorization includes all unique image IDs');
$markup=$renderer::render($widgetLayout,[99],37);
designCheck(str_contains($markup,'href="/join">Join &lt;today&gt;</a>')&&!str_contains($markup,'Join <today>'),'Button label escaped and local destination retained');
designCheck(str_contains($markup,'/design/page-asset/37/99')&&!str_contains($markup,'/design/page-asset/37/42')
    &&str_contains($markup,'Second &quot;photo&quot;'),'Gallery renders only approved assets through page-scoped delivery');
foreach (['javascript:alert(1)','//example.invalid','https://example.invalid','/admin','/p/../admin','/join?redirect=evil','/p/a%2fb'] as $target) {
    $bad=$widgetLayout;$bad['rows'][0]['columns'][0]['elements'][1]['target']=$target;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Unsafe button target refused');
}
foreach ([[],array_fill(0,9,$galleryWidget['items'][0]),[['asset_id'=>0,'alt'=>'Invalid']],[['asset_id'=>42,'alt'=>'','src'=>'https://example.invalid']]] as $images) {
    $bad=$widgetLayout;$bad['rows'][0]['columns'][1]['elements'][2]['items']=$images;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Malformed or excessive gallery images refused');
}
$galleryHeavy=['type'=>'gallery','items'=>array_fill(0,8,['asset_id'=>42,'alt'=>'']),'columns'=>4,'gap'=>12];
$bad=['version'=>1,'rows'=>[['columns'=>[
    ['width'=>6,'elements'=>array_fill(0,20,$galleryHeavy)],
    ['width'=>6,'elements'=>array_fill(0,6,$galleryHeavy)]
],'gap'=>16]]];
$rejected=false;
try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
designCheck($rejected,'Layout-wide image limit prevents excessive galleries');
designCheck(str_contains($source,'data-palette-type="button"')&&str_contains($source,'data-palette-type="gallery"')
    &&str_contains($builder,'function galleryPreview')&&str_contains($builder,'function buttonPreview')
    &&str_contains($studioCSS,'.vl-gallery-4'),'Button and gallery editing and responsive styles are available');

$custom=$widgetLayout;
$custom['rows'][0]['background_hex']='#aabbcc';
$custom['rows'][0]['background_asset_id']=101;
$custom['rows'][0]['background_fit']='contain';
$custom['rows'][0]['background_opacity']=35;
$custom['rows'][0]['columns'][0]['elements'][0]['color_hex']='#fedcba';
designCheck($layoutClass::decode(json_encode($custom,JSON_THROW_ON_ERROR))===$custom,'Custom colors and background properties round trip');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($custom)===[101,42,99],'Background assets participate in authorization');
$markup=$renderer::render($custom,[101],37);
designCheck(str_contains($markup,'vl-custom-bg-aabbcc')&&str_contains($markup,'vl-custom-text-fedcba')
    &&str_contains($markup,'structured-row-background vl-fit-contain vl-opacity-35')
    &&str_contains($markup,'/design/page-asset/37/101')&&!str_contains($markup,'style='),'Authorized background and custom color classes render without inline CSS');
designCheck(!str_contains($renderer::render($custom,[],37),'/design/page-asset/37/101'),'Unapproved background asset omitted');
$css=$renderer::colorsCss($custom);
designCheck(str_contains($css,'.structured-row.vl-custom-bg-aabbcc{background-color:#aabbcc}')
    &&str_contains($css,'.structured-text.vl-custom-text-fedcba{color:#fedcba}'),'Custom colors are emitted as strict selectors');
foreach (['background_hex'=>'#fff;display:none','background_asset_id'=>0,'background_fit'=>'url(https://example.invalid)','background_opacity'=>101] as $key=>$badValue) {
    $bad=$custom;$bad['rows'][0][$key]=$badValue;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Unsafe background property refused');
}
$bad=$custom;$bad['rows'][0]['columns'][0]['elements'][0]['color_hex']='red!important';
$rejected=false;
try {$renderer::colorsCss($bad);} catch (RuntimeException) {$rejected=true;}
designCheck($rejected,'Unsafe custom text CSS refused');
designCheck(str_contains($builder,"colorControl('Custom background'")&&str_contains($builder,"colorControl('Custom text color'")
    &&str_contains($studioCSS,'.vl-opacity-35{opacity:0.35}'),'Custom color pickers and opacity styles connected');
$customPage=Layout::site('About','Fallback',[],'Local Studio',false,['page_visual_layout'=>$custom,'page_visual_id'=>37,'page_visual_assets'=>[101]],false,'about');
designCheck(str_contains($customPage,'href="/design.css?layout_page=37"'),'Published page uses scoped color stylesheet');

$responsive=$layout;
$responsive['rows'][0]['vertical_align']='center';
$responsive['rows'][0]['phone_order']='reverse';
$responsive['rows'][0]['columns'][0]['elements'][0]['tablet_size']=28;
$responsive['rows'][0]['columns'][0]['elements'][0]['phone_size']=18;
$responsive['rows'][0]['columns'][1]['elements'][0]['tablet_width']=75;
$responsive['rows'][0]['columns'][1]['elements'][0]['phone_width']=90;
$responsive['rows'][0]['columns'][1]['elements'][0]['rotation']=-35;
$responsive['rows'][0]['columns'][1]['elements'][0]['offset_x']=-12;
$responsive['rows'][0]['columns'][1]['elements'][0]['offset_y']=24;
$responsive['rows'][0]['columns'][1]['elements'][0]['layer']=3;
$responsive['rows'][0]['columns'][1]['elements'][0]['radius']=16;
designCheck($layoutClass::decode(json_encode($responsive,JSON_THROW_ON_ERROR))===$responsive,'Responsive appearance and placement round trip');
$markup=$renderer::render($responsive,[42]);
designCheck(str_contains($markup,'vl-vertical-center vl-phone-order-reverse')
    &&str_contains($markup,'vl-tablet_size-28 vl-phone_size-18')
    &&str_contains($markup,'vl-tablet_width-75 vl-phone_width-90 vl-rotation-n35 vl-offset_x-n12 vl-offset_y-p24 vl-layer-p3 vl-radius-p16')
    &&!str_contains($markup,'style='),'Responsive and transform classes render safely');
foreach (['tablet_width'=>9,'phone_width'=>101,'rotation'=>181,'offset_x'=>-49,'offset_y'=>49,'layer'=>6,'radius'=>49] as $key=>$value) {
    $bad=$responsive;$bad['rows'][0]['columns'][1]['elements'][0][$key]=$value;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid image placement or responsive width refused');
}
foreach (['tablet_size'=>11,'phone_size'=>97] as $key=>$value) {
    $bad=$responsive;$bad['rows'][0]['columns'][0]['elements'][0][$key]=$value;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid responsive text size refused');
}
foreach (['vertical_align'=>'absolute','phone_order'=>'arbitrary'] as $key=>$value) {
    $bad=$responsive;$bad['rows'][0][$key]=$value;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid row alignment refused');
}
designCheck(str_contains($studioCSS,'.vl-rotation-n180{--vl-rotation:-180deg}')
    &&str_contains($studioCSS,'.vl-offset_y-p48{--vl-y:48px}')
    &&str_contains($studioCSS,'.structured-image.vl-phone_width-100{width:100%}')
    &&str_contains($studioCSS,'.structured-text.vl-tablet_size-12{font-size:12px}'),
    'Bounded responsive and placement controls have matching CSS');
designCheck(str_contains($builder,'function responsiveControls')&&str_contains($builder,"control('Rotation'")
    &&str_contains($builder,"control('Horizontal offset'")&&str_contains($builder,"choiceControl('Phone column order'"),
    'Responsive controls and placement editing connected');

$globalDesign=['global_header_layout'=>$layout,'global_header_assets'=>[42],'global_footer_layout'=>$layout,'global_footer_assets'=>[]];
$globalPage=Layout::site('About','Normal page',[],'Local Studio',false,$globalDesign,false,'about');
designCheck(str_contains($globalPage,'class="global-visual-header"')&&str_contains($globalPage,'class="global-visual-footer"')
    &&str_contains($globalPage,'src="/design/global-asset/header/42"')&&!str_contains($globalPage,'/design/global-asset/footer/42')
    &&str_contains($globalPage,'Normal page')&&str_contains($globalPage,'href="/members/login"'),
    'Shared regions preserve navigation and normal page content with scoped asset access');
designCheck(!str_contains(Layout::site('About','Preview',[],'Local Studio',false,$globalDesign,true,'about'),'class="global-visual-header"'),
    'Existing saved page preview does not expose shared publication');
$regionEditor=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>2,'layout'=>$layout],null,'Home','published','private-csrf',false,
    ['layout_region'=>'header','global_regions_available'=>true,'current_slug'=>'home'],
);
$regionDesign=$globalDesign+['live_editor_region'=>'header'];
$regionPage=Layout::site('Home','Published page body',[],'Local Studio',true,$regionDesign,false,'home',$regionEditor);
designCheck(substr_count($regionPage,'data-live-layout-canvas')===1
    &&str_contains($regionPage,'class="global-visual-header"><section class="structured-layout site-container live-editable-layout"')
    &&str_contains($regionPage,'/admin/design/asset/42')
    &&str_contains($regionPage,'/admin/design/live.css?layout_region=header')
    &&str_contains($regionPage,'Published page body')
    &&str_contains($regionPage,'href="/members/report"')
    &&str_contains($regionPage,'href="/members/login"'),
    'Shared header editing mounts exactly one private canvas without replacing core navigation or safety links');
designCheck(substr_count($regionEditor,'name="layout_region" value="header"')===3
    &&substr_count($regionEditor,'name="design_action" value="global_layout_draft"')===2
    &&substr_count($regionEditor,'name="layout_recovery_import" value="1"')===1
    &&str_contains($regionEditor,'name="design_action" value="global_layout_draft"')
    &&str_contains($regionEditor,'name="design_action" value="global_layout_publish"')
    &&!str_contains($regionEditor,'name="layout_page"')
    &&!str_contains($regionEditor,'data-live-theme-customization')
    &&str_contains($regionEditor,'href="/?edit=1&amp;layout_region=footer"'),
    'Shared region forms are scoped to existing global save and publication actions');
$footerEditor=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>\AdultCore\Design\VisualLayout::empty()],null,'Home','published','private-csrf',false,
    ['layout_region'=>'footer','global_regions_available'=>true,'current_slug'=>'home'],
);
$footerDesign=['live_editor_region'=>'footer','global_footer_layout'=>\AdultCore\Design\VisualLayout::empty(),'global_footer_assets'=>[]];
$footerPage=Layout::site('Home','Published body',[],'Local Studio',true,$footerDesign,false,'home',$footerEditor);
designCheck(str_contains($footerPage,'class="global-visual-footer"><section class="structured-layout site-container live-editable-layout"')
    &&substr_count($footerPage,'data-live-layout-canvas')===1
    &&str_contains($footerPage,'href="/p/privacy"')
    &&str_contains($footerPage,'href="/p/terms"')
    &&str_contains($footerPage,'href="/p/support"')
    &&str_contains($footerPage,'href="/members/report"'),
    'Empty shared footer remains editable with fixed safety and legal links outside the canvas');
designCheck(!str_contains(Layout::site('Home','Published body',[],'Local Studio',true,$regionDesign,false,'home'),'data-live-layout-canvas'),
    'Private shared canvas requires authenticated editor markup');

$rejected=false;
try {$renderer::render($layout,[42],null,'admin');} catch (RuntimeException) {$rejected=true;}
designCheck($rejected,'Unknown shared layout region rejected');
designCheck(str_contains($source,'global_layout_draft')&&str_contains($source,'global_layout_publish')
    &&str_contains($source,'layout_region=header')&&str_contains($source,'layout_region=footer'),
    'Shared region editor and explicit publication controls connected');

designCheck(str_contains($source,'GlobalVisualLayoutHistory($pdo))->restore($region,$revision,$source)')
    &&str_contains($source,'saveFromDraft($pageId,$revision,$row,$name,$region)')
    &&str_contains($source,"'Ambiguous layout scope.'"),
    'Shared region history and section actions explicitly preserve scope');
designCheck(\AdultCore\Design\GlobalVisualLayoutHistory::RETAIN===30,
    'Shared regions retain a bounded private revision history');

$navClass=\AdultCore\Design\VisualNavigation::class;
$navItems=[['page_id'=>42,'label'=>'About <us>'],['page_id'=>99,'label'=>'']];
designCheck($navClass::decode(json_encode($navItems,JSON_THROW_ON_ERROR))===$navItems,'Custom menu preserves order and labels');
foreach ([
    [['page_id'=>42,'label'=>'A'],['page_id'=>42,'label'=>'B']],
    [['page_id'=>0,'label'=>'A']],
    [['page_id'=>42,'label'=>'A','href'=>'https://example.invalid']],
    [['page_id'=>42,'label'=>str_repeat('a',81)]]
] as $badMenu) {
    $rejected=false;
    try {$navClass::decode(json_encode($badMenu,JSON_THROW_ON_ERROR));} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid custom menu refused');
}
$customNavPage=Layout::site('About','Body',[['slug'=>'about','title'=>'About <us>']],'Local Studio',false,[],false,'about');
designCheck(str_contains($customNavPage,'About &lt;us&gt;')&&str_contains($customNavPage,'href="/members/login"'),
    'Custom labels are escaped and account links remain available');

$nestedMenu=[['page_id'=>42,'label'=>'Parent'],['page_id'=>99,'label'=>'Child','parent_id'=>42]];
designCheck($navClass::decode(json_encode($nestedMenu,JSON_THROW_ON_ERROR))===$nestedMenu,'Dropdown menu preserves parent relationship');
foreach ([
    [['page_id'=>42,'label'=>'A','parent_id'=>42]],
    [['page_id'=>42,'label'=>'A','parent_id'=>99]],
    [['page_id'=>42,'label'=>'A','parent_id'=>99],['page_id'=>99,'label'=>'B','parent_id'=>42]],
    [['page_id'=>42,'label'=>'A'],['page_id'=>99,'label'=>'B','parent_id'=>42],['page_id'=>100,'label'=>'C','parent_id'=>99]],
    [['page_id'=>42,'label'=>'A'],['page_id'=>99,'label'=>'B','parent_id'=>'42']]
] as $badMenu) {
    $rejected=false;
    try {$navClass::decode(json_encode($badMenu,JSON_THROW_ON_ERROR));} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid dropdown relationship refused');
}
$dropdownPage=Layout::site('Child','Body',[['slug'=>'parent','title'=>'Parent <link>','children'=>[['slug'=>'child','title'=>'Child <link>']]]],'Local Studio',false,[],false,'child');
designCheck(str_contains($dropdownPage,'<details class="site-nav-dropdown" open>')
    &&str_contains($dropdownPage,'href="/p/child" aria-current="page"')
    &&str_contains($dropdownPage,'Parent &lt;link&gt;')&&str_contains($dropdownPage,'Child &lt;link&gt;'),
    'Active child opens native dropdown and labels are escaped');
designCheck(str_contains($studioCSS,'.site-nav-children')&&str_contains($studioCSS,'.visual-nav-child'),
    'Dropdown and nested navigation editor styles present');

$nested=$layout;
$nested['rows'][0]['columns'][0]['elements']=[['type'=>'container','elements'=>[
    ['type'=>'text','text'=>'Nested <text>','size'=>24,'align'=>'left','color_hex'=>'#123456'],
    ['type'=>'image','asset_id'=>99,'width'=>80,'alt'=>'Nested image'],
    ['type'=>'gallery','items'=>[['asset_id'=>100,'alt'=>'Gallery']],'columns'=>1,'gap'=>12]
],'direction'=>'row','gap'=>12,'padding'=>16,'background'=>'ink']];
designCheck($layoutClass::decode(json_encode($nested,JSON_THROW_ON_ERROR))===$nested,'Nested container round trip');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($nested)===[99,100,42],'Nested image authorization includes gallery descendants');
$markup=$renderer::render($nested,[99],37);
designCheck(str_contains($markup,'structured-container vl-container-row vl-gap-12 vl-pad-16 vl-bg-ink')
    &&str_contains($markup,'Nested &lt;text&gt;')&&str_contains($markup,'/design/page-asset/37/99')
    &&!str_contains($markup,'/design/page-asset/37/100')&&!str_contains($markup,'/design/page-asset/37/42'),
    'Nested rendering escapes text and excludes unapproved child images');
designCheck(str_contains($renderer::colorsCss($nested),'.structured-text.vl-custom-text-123456{color:#123456}'),'Nested text colors included in scoped stylesheet');
$group=$nested['rows'][0]['columns'][0]['elements'][0];
foreach ([
    array_replace($group,['elements'=>[$group]]),
    array_replace($group,['elements'=>array_fill(0,13,$group['elements'][0])]),
    array_replace($group,['direction'=>'absolute']),
    array_replace($group,['padding'=>65])
] as $badGroup) {
    $bad=$nested;$bad['rows'][0]['columns'][0]['elements']=[$badGroup];
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Excessive nesting or invalid group fields refused');
}
$heavyGroup=array_replace($group,['elements'=>array_fill(0,12,$group['elements'][0])]);
$bad=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>array_fill(0,16,$heavyGroup)]],'gap'=>16]]];
$rejected=false;
try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
designCheck($rejected,'Container descendants count toward the 200-widget document limit');
designCheck(str_contains($source,'data-palette-type="container"')&&str_contains($builder,'renderElements(nested,item,ri,ci)')
    &&str_contains($studioCSS,'.visual-nested-container'),'Nested editing and palette are connected');

$deviceLayout=$nested;
$deviceLayout['rows'][0]['tablet_gap']=24;
$deviceLayout['rows'][0]['phone_gap']=8;
$deviceLayout['rows'][0]['tablet_padding']=20;
$deviceLayout['rows'][0]['phone_padding']=4;
$deviceLayout['rows'][0]['hidden_on']=['desktop'];
$deviceLayout['rows'][0]['columns'][1]['hidden_on']=['phone'];
$deviceLayout['rows'][0]['columns'][0]['elements'][0]['hidden_on']=['tablet'];
$deviceLayout['rows'][0]['columns'][0]['elements'][0]['elements'][1]['hidden_on']=['phone'];
designCheck($layoutClass::decode(json_encode($deviceLayout,JSON_THROW_ON_ERROR))===$deviceLayout,'Device visibility and spacing round trip');
$markup=$renderer::render($deviceLayout,[99,42],37);
designCheck(str_contains($markup,'vl-tablet_gap-24 vl-phone_gap-8 vl-tablet_padding-20 vl-phone_padding-4 vl-hide-desktop')
    &&str_contains($markup,'structured-column vl-col-5 vl-hide-phone')
    &&str_contains($markup,'structured-widget vl-hide-tablet')
    &&str_contains($markup,'structured-container-item vl-hide-phone'),
    'Responsive visibility classes apply to rows, columns, groups and nested widgets');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($deviceLayout)===[99,100,42]
    &&!str_contains($renderer::render($deviceLayout,[],37),'/design/page-asset/37/99'),
    'Device hiding does not bypass image authorization');
foreach ([['phone','phone'],['tv'],['desktop',false],['phone'=>true],'phone'] as $badVisibility) {
    $bad=$deviceLayout;$bad['rows'][0]['hidden_on']=$badVisibility;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid device visibility refused');
}
foreach (['phone_gap'=>65,'tablet_padding'=>-1,'phone_padding'=>'12'] as $key=>$value) {
    $bad=$deviceLayout;$bad['rows'][0][$key]=$value;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid responsive spacing refused');
}
designCheck(str_contains($studioCSS,'.vl-hide-phone{display:none!important}')
    &&str_contains($studioCSS,'.structured-row.vl-phone_padding-4{padding:4px}')
    &&str_contains($builder,'function visibilityControl')&&str_contains($builder,'function deviceValue'),
    'Responsive visibility and spacing controls connected to public styles');

$free=$nested;
$free['rows'][0]['columns'][0]['elements'][0]['direction']='free';
$free['rows'][0]['columns'][0]['elements'][0]['canvas_height']=420;
$free['rows'][0]['columns'][0]['elements'][0]['elements'][0]['placement']=['x'=>20,'y'=>30,'width'=>60,'layer'=>4];
designCheck($layoutClass::decode(json_encode($free,JSON_THROW_ON_ERROR))===$free,'Free canvas placement round trip');
$markup=$renderer::render($free,[99],37);
designCheck(str_contains($markup,'vl-container-free')&&str_contains($markup,'vl-canvas-height-420')
    &&str_contains($markup,'vl-canvas-x-20 vl-canvas-y-30 vl-canvas-width-60 vl-canvas-layer-4')
    &&str_contains($markup,'vl-canvas-x-0 vl-canvas-y-10 vl-canvas-width-50 vl-canvas-layer-0')
    &&str_contains($markup,'/design/page-asset/37/99')&&!str_contains($markup,'style='),
    'Free canvas renders bounded class coordinates with existing asset scope');
foreach ([
    ['x'=>50,'y'=>30,'width'=>60,'layer'=>4],
    ['x'=>0,'y'=>91,'width'=>60,'layer'=>4],
    ['x'=>0,'y'=>30,'width'=>9,'layer'=>4],
    ['x'=>0,'y'=>30,'width'=>60,'layer'=>6],
    ['x'=>'0','y'=>30,'width'=>60,'layer'=>4],
    ['x'=>0,'y'=>30,'width'=>60,'layer'=>4,'css'=>'position:fixed']
] as $invalidPlacement) {
    $bad=$free;$bad['rows'][0]['columns'][0]['elements'][0]['elements'][0]['placement']=$invalidPlacement;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid free placement refused');
}
foreach ([159,801,321] as $invalidHeight) {
    $bad=$free;$bad['rows'][0]['columns'][0]['elements'][0]['canvas_height']=$invalidHeight;
    $rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid free canvas height refused');
}
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($free)===[99,100,42]
    &&!str_contains($renderer::render($free,[],37),'/design/page-asset/37/99'),'Free placement cannot bypass image authorization');
designCheck(str_contains($builder,'function canvasStage')&&str_contains($builder,'function applyPlacement')
    &&str_contains($studioCSS,'.vl-canvas-height-420{height:420px}'),'Free canvas editor and public styling connected');

$portableTemplate=\AdultCore\Design\VisualPageTemplates::portable($free);
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($portableTemplate)===[],'Portable template omits nested gallery and image references');
designCheck($portableTemplate['rows'][0]['columns'][0]['elements'][0]['elements'][0]['text']==='Nested <text>'
    &&$portableTemplate['rows'][0]['columns'][0]['elements'][0]['direction']==='free'
    &&$portableTemplate['rows'][0]['columns'][0]['elements'][0]['elements'][0]['placement']['x']===20,'Portable export preserves non-image widget styling and placement');
designCheck(!isset(\AdultCore\Design\VisualPageTemplates::portable($custom)['rows'][0]['background_asset_id']),'Portable export omits background image IDs');
designCheck(str_contains($source,'template_export')&&str_contains($source,'template_import')
    &&str_contains($source,'confirm_template')&&str_contains($source,'attachment; filename="layout-template-'),
    'Template management includes confirmed apply and private JSON attachment');
designCheck(str_contains($source,'template_rename')&&str_contains($source,'template_expected_name')
    &&str_contains($source,'template_duplicate')&&str_contains($source,'template slots used'),
    'Template management exposes stale-safe rename, duplication and capacity');

$frontPage=Layout::site('Edit About','Public body',[],'Local Studio',false,[],false,'about','<div data-visual-layout-editor>Private editor fixture</div>');
designCheck(str_contains($frontPage,'frontend-edit-main')&&str_contains($frontPage,'Private editor fixture')
    &&str_contains($frontPage,'site-header')&&str_contains($frontPage,'site-footer')
    &&str_contains($frontPage,'Public body')&&str_contains($frontPage,'live-page-editor-active')
    &&str_contains($frontPage,'/assets/live-page-editor.js')&&str_contains($frontPage,'/assets/live-theme-editor.js'),
    'Live editor overlays the actual rendered page and loads its bounded layout and theme-layer enhancements');
$ordinary=Layout::site('About','Public body',[],'Local Studio',false,[],false,'about');
designCheck(!str_contains($ordinary,'frontend-edit-main')&&!str_contains($ordinary,'data-visual-layout-editor')
    &&!str_contains($ordinary,'live-page-editor.js')&&!str_contains($ordinary,'live-theme-editor.js')
    &&str_contains($ordinary,'Public body'),'Ordinary public layout has no private editor');
$emptyLiveDraft=Layout::site('Edit Home','Installed page body',[],'Local Studio',true,[
    'live_editor_private'=>true,
    'visual_layout'=>['version'=>1,'rows'=>[]],
    'visual_private_assets'=>[],
],false,'home','<div data-live-page-editor>Private editor fixture</div>');
designCheck(str_contains($emptyLiveDraft,'Installed page body')
    &&str_contains($emptyLiveDraft,'data-live-page-editor')
    &&!str_contains($emptyLiveDraft,'data-live-layout-canvas'),
    'Empty private draft preserves the actual installed page instead of replacing it with a blank canvas');
$publicSource=(string)file_get_contents(dirname(__DIR__).'/src/Website/PublicSite.php');
$indexSource=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
$adminSource=(string)file_get_contents(dirname(__DIR__).'/src/Http/AdminController.php');
designCheck(str_contains($indexSource,"(\$_GET['edit']??null)==='1'")
    &&str_contains($indexSource,'handleLiveEditor')&&str_contains($adminSource,'function handleLiveEditor')
    &&str_contains($publicSource,'function handleEditor')&&str_contains($publicSource,'VisualLayoutDrafts')
    &&str_contains($publicSource,"unset(\$presentation['editor_state'])"),
    'Explicit public edit requests authenticate before loading private drafts on the same page URL');
designCheck(str_contains($source,"(\$_GET['live']??null)==='1'")
    &&str_contains($source,'liveEditorLocation')
    &&str_contains($adminSource,'Cache-Control: private, no-store, max-age=0')
    &&str_contains($adminSource,'X-Robots-Tag: noindex, nofollow'),
    'Live page editor uses protected scoped mutations and non-cacheable rendering');
$adminEditorMarkup=$renderer::renderAdminEditor($custom,[101]);
designCheck(str_contains($adminEditorMarkup,'data-live-layout-canvas')
    &&str_contains($adminEditorMarkup,'data-live-row="0"')
    &&str_contains($adminEditorMarkup,'data-live-column="0:0"')
    &&str_contains($adminEditorMarkup,'data-live-node="0:0:0"')
    &&str_contains($adminEditorMarkup,'/admin/design/asset/101'),
    'Authenticated renderer exposes bounded selection coordinates and private asset routes');
$liveEditorSource=(string)file_get_contents(dirname(__DIR__).'/src/Design/LivePageEditor.php');
$liveEditorJs=(string)file_get_contents(dirname(__DIR__).'/public/assets/live-page-editor.js');
$liveThemeEditorJs=(string)file_get_contents(dirname(__DIR__).'/public/assets/live-theme-editor.js');
designCheck(str_contains($liveEditorSource,'LIVE PAGE EDITOR')&&str_contains($liveEditorSource,'Publish saved draft')
    &&str_contains($liveEditorJs,'contenteditable')&&str_contains($liveEditorJs,'beforeunload')
    &&str_contains($liveEditorJs,"Save and reload the private draft before publishing it.")
    &&str_contains($liveEditorJs,'if (!dirty && !autosaving && !autoStopped && !externalFormsStale) return; event.preventDefault();')
    &&str_contains($liveEditorJs,'if (!dirty && !autosaving && !autoStopped) return; event.preventDefault();'),
    'Live editor supplies direct editing, device preview, draft save, dirty-state protection and separate publication');
designCheck(str_contains($liveEditorSource,'data-live-recovery-download')
    &&str_contains($liveEditorJs,'if (!autoStopped || !recoveryJson || !recoveryPanel || recoveryPanel.hidden) return;')
    &&str_contains($liveEditorJs,'new Blob([captured],')
    &&str_contains($liveEditorJs,'URL.revokeObjectURL(url)')
    &&str_contains($liveEditorJs,"link.download = 'adult-core-private-layout-recovery.json'"),
    'Recovery download is explicit, conflict-only and contains only the current layout');
designCheck(str_contains($liveEditorSource,'data-live-recovery-import')
    &&str_contains($liveEditorSource,'name="confirm_recovery_import" value="1" required')
    &&str_contains($liveEditorJs,'const raw = await file.text();')
    &&str_contains($liveEditorJs,'snapshot() !== savedSnapshot')
    &&str_contains($source,"array_key_exists('layout_recovery_import',\$_POST)")
    &&str_contains($source,"array_key_exists('layout_autosave',\$_POST)")
    &&str_contains($source,'Invalid recovery layout scope.'),
    'Recovery import uses explicit confirmation, a fresh private draft and the existing scoped save authority');
$historyWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>4,'layout'=>$custom],37,'Private page','draft','private-csrf',false,
    ['private_page_editor'=>true,'layout_history'=>[
        ['revision'=>4,'saved_at'=>'2026-12-12 12:00:00'],
        ['revision'=>2,'saved_at'=>'<unsafe>'],
        ['revision'=>5,'saved_at'=>'future'],
    ]],
);
designCheck(str_contains($historyWorkspace,'class="live-editor-history-form"')
    &&str_contains($historyWorkspace,'name="design_action" value="layout_restore"')
    &&str_contains($historyWorkspace,'name="layout_page" value="37"')
    &&str_contains($historyWorkspace,'name="confirm_restore" value="1" required')
    &&str_contains($historyWorkspace,'<option value="2">Revision 2')
    &&str_contains($historyWorkspace,'&lt;unsafe&gt;')
    &&!str_contains($historyWorkspace,'<option value="4">Revision 4')
    &&!str_contains($historyWorkspace,'<option value="5">Revision 5'),
    'Live history projects earlier scoped revision metadata, escaped dates and explicit confirmation');
$unavailableHistoryWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>4,'layout'=>$custom],37,'Private page','draft','private-csrf',false,
    ['private_page_editor'=>true,'layout_history_unavailable'=>true,'layout_history'=>[['revision'=>2,'saved_at'=>'old']]],
);
designCheck(str_contains($unavailableHistoryWorkspace,'data-live-layout-history-unavailable')
    &&str_contains($unavailableHistoryWorkspace,'id="live-editor-save"')
    &&!str_contains($unavailableHistoryWorkspace,'class="live-editor-history-form"'),
    'Unavailable history remains visible but cannot disable private editing or offer an unverified restore');
designCheck(str_contains($liveEditorJs,'function responsiveOverride')
    &&str_contains($liveEditorJs,'delete item[field]')
    &&str_contains($liveEditorJs,"responsiveOverride(group, row, 'gap',")
    &&str_contains($liveEditorJs,"responsiveOverride(group, row, 'padding',")
    &&str_contains($liveEditorJs,"responsiveOverride(group, item, 'size',")
    &&str_contains($liveEditorJs,"responsiveOverride(group, item, 'width',")
    &&str_contains($liveEditorJs,'rowResponsiveControls(row)'),
    'Live responsive overrides reuse bounded canonical fields with independent inheritance resets');
designCheck(str_contains($liveEditorSource,'data-live-history-context="layout"')
    &&str_contains($liveEditorJs,"setHistoryContext('theme')")
    &&str_contains($liveEditorJs,"setHistoryContext('layout')")
    &&str_contains($liveEditorJs,"themeHistoryButton('undo')")
    &&str_contains($liveEditorSource,'data-live-chronological-history')
    &&str_contains($liveEditorJs,'function historyTarget(direction)')
    &&str_contains($liveThemeEditorJs,'adultcore-live-clear-layout-redo')
    &&str_contains($liveThemeEditorJs,'adultcore-live-theme-history-updated')
    &&str_contains($liveThemeEditorJs,'const alignmentAnchors = [0, 25, 50, 75, 100]')
    &&str_contains($liveThemeEditorJs,'pointer.altKey')
    &&str_contains($liveThemeEditorJs,'clearAlignmentGuides()'),
    'Toolbar history follows selected editing context and delegates artwork undo to its existing history');
$pageDetailsWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],37,'Private page','draft','private-csrf',false,
    ['private_page_editor'=>true,'page_details'=>['id'=>37,'revision'=>8,'slug'=>'private-page','title'=>'<private>','status'=>'draft']],
);
designCheck(str_contains($pageDetailsWorkspace,'data-live-page-details')
    &&str_contains($pageDetailsWorkspace,'name="action" value="rename_live_draft"')
    &&str_contains($pageDetailsWorkspace,'name="action" value="duplicate_live_draft"')
    &&str_contains($pageDetailsWorkspace,'name="action" value="duplicate_live_visual_draft"')
    &&str_contains($pageDetailsWorkspace,'name="confirm_visual_copy" value="1" required')
    &&str_contains($pageDetailsWorkspace,'name="action" value="publish_live_page"')
    &&str_contains($pageDetailsWorkspace,'Type PUBLISH PAGE')
    &&!str_contains($pageDetailsWorkspace,'name="action" value="unpublish_live_page"')
    &&substr_count($pageDetailsWorkspace,'name="revision" value="8"')===4
    &&str_contains($pageDetailsWorkspace,'value="&lt;private&gt;"')
    &&!str_contains($pageDetailsWorkspace,'name="status"'),
    'Live page details expose revision-bound rename, copy and explicit page visibility forms without a status input');
$publishedDetailsWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],37,'Public page','published','private-csrf',false,
    ['page_details'=>['id'=>37,'revision'=>8,'slug'=>'public-page','title'=>'Public page','status'=>'published']],
);
designCheck(str_contains($publishedDetailsWorkspace,'name="action" value="unpublish_live_page"')
    &&str_contains($publishedDetailsWorkspace,'Type UNPUBLISH PAGE')
    &&!str_contains($publishedDetailsWorkspace,'name="action" value="publish_live_page"')
    &&!str_contains($publishedDetailsWorkspace,'name="action" value="rename_live_draft"'),
    'Published page visibility action is explicit and cannot use private rename');
$seoStateFixture=[
    'page'=>['id'=>37,'slug'=>'private-page','title'=>'Private page','status'=>'draft'],
    'revision'=>4,'draft'=>\AdultCore\Website\PageSeo::defaults(),
    'published_revision'=>null,'published'=>null,
];
$seoFieldsFixture=\AdultCore\Http\PageSeoController::editorFields($seoStateFixture,'private-csrf',null,true);
$seoWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],37,'Private page','draft','private-csrf',false,
    ['private_page_editor'=>true,'current_slug'=>'private-page','seo_page_id'=>37,
        'seo_available'=>true,'seo_scope'=>true,'seo_markup'=>$seoFieldsFixture],
);
designCheck(str_contains($seoWorkspace,'data-live-seo-workspace')
    &&str_contains($seoWorkspace,'/admin/page/preview?id=37&amp;edit=1&amp;seo=1')
    &&substr_count($seoFieldsFixture,'action="/admin/marketing/seo?live=1"')===2
    &&substr_count($seoFieldsFixture,'name="page_id" value="37"')===2
    &&substr_count($seoFieldsFixture,'name="revision" value="4"')===2
    &&str_contains($seoFieldsFixture,'name="meta_description"')
    &&str_contains($seoFieldsFixture,'PUBLISH PAGE SEO')
    &&!str_contains($seoFieldsFixture,'name="canonical"'),
    'Private page SEO uses the same bounded forms, page identity and independent publication authority');
$privatePageWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],37,'Private page','draft','private-csrf',false,
    ['private_page_editor'=>true,'current_slug'=>'private-page','pages'=>[
        ['id'=>37,'slug'=>'private-page','title'=>'Private page','status'=>'draft']]],
);
designCheck(str_contains($privatePageWorkspace,'PRIVATE PAGE EDITOR')
    &&str_contains($privatePageWorkspace,'Publish layout only')
    &&str_contains($privatePageWorkspace,'href="/admin/page/preview?id=37&amp;edit=1" aria-current="page"')
    &&str_contains($privatePageWorkspace,'href="/admin/page?id=37"')
    &&substr_count($privatePageWorkspace,'name="layout_page" value="37"')===3
    &&substr_count($privatePageWorkspace,'name="design_action" value="page_layout_draft"')===2
    &&substr_count($privatePageWorkspace,'name="layout_recovery_import" value="1"')===1
    &&str_contains($privatePageWorkspace,'data-live-create-page')
    &&str_contains($privatePageWorkspace,'name="action" value="create_live_draft"')
    &&!str_contains($privatePageWorkspace,'name="status" value="published"'),
    'Private visual page workspace uses existing scoped layout forms and draft-only creation');
$navigationWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],null,'Home','published','private-csrf',true,
    ['live_navigation'=>true,'navigation_markup'=>'<form data-visual-navigation></form>'],
);
$navigationPage=Layout::site('Home','Published body',[['slug'=>'about','title'=>'Private draft navigation']], 'Local Studio',true,
    ['live_navigation_preview'=>true],false,'home',$navigationWorkspace);
designCheck(str_contains($navigationWorkspace,'data-live-navigation-workspace')
    &&str_contains($navigationWorkspace,'href="/?edit=1&amp;navigation=1" aria-current="page"')
    &&str_contains($navigationPage,'inert data-live-navigation-preview')
    &&str_contains($navigationPage,'Private draft navigation')
    &&str_contains($navigationPage,'href="/members/report"'),
    'Authenticated navigation scope renders inert actual header with fixed safety links');
designCheck(!str_contains(Layout::site('Home','Published body',[], 'Local Studio',true,
    ['live_navigation_preview'=>true],false,'home'),'data-live-navigation-preview'),
    'Navigation preview flag cannot enable private controls without editor markup');
$globalStyleWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],null,'Home','published','private-csrf',true,
    ['global_colors'=>['revision'=>4,'published_revision'=>2,'styles'=>GlobalColors::defaults()],
        'global_styles'=>['revision'=>5,'published_revision'=>null,'styles'=>GlobalTextStyles::defaults()]],
);
preg_match_all('~<form\b[^>]*>.*?</form>~s',$globalStyleWorkspace,$liveStyleForms);
$independentStyleForms=array_filter($liveStyleForms[0],static fn(string $form):bool=>
    str_contains($form,'class="live-editor-global-style-form"'));
$independentStyles=implode('',$independentStyleForms);
designCheck(count($independentStyleForms)===4
    &&substr_count($independentStyles,'name="colors_revision" value="4"')===2
    &&substr_count($independentStyles,'name="styles_revision" value="5"')===2
    &&str_contains($independentStyles,'name="colors[primary]"')
    &&str_contains($independentStyles,'name="styles[heading][line_height]"')
    &&str_contains($independentStyles,'name="confirm_colors" value="1" required')
    &&str_contains($independentStyles,'name="confirm_styles" value="1" required')
    &&str_contains($independentStyles,'value="global_colors_save"')
    &&str_contains($independentStyles,'value="global_styles_publish"'),
    'Live global style forms reuse independent revision and explicit publication authorities');
$recipeForms=array_filter($liveStyleForms[0],static fn(string $form):bool=>
    str_contains($form,'name="design_action" value="brand_style_apply"'));
$recipeMarkup=implode('',$recipeForms);
designCheck(count($recipeForms)===1
    &&substr_count($recipeMarkup,'name="colors_revision" value="4"')===1
    &&substr_count($recipeMarkup,'name="styles_revision" value="5"')===1
    &&str_contains($recipeMarkup,'name="confirm_brand_style" value="1" required')
    &&str_contains($recipeMarkup,'data-live-replace-style-drafts'),
    'The live brand recipe submits both exact private revisions with explicit confirmation');
$liveWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],null,'Home','published','private-csrf',true,
    ['current_slug'=>'home','theme_id'=>'midnight-luxury','theme_page'=>'home','pages'=>[
        ['id'=>1,'slug'=>'home','title'=>'Home','status'=>'published'],
        ['id'=>2,'slug'=>'about','title'=>'About','status'=>'published'],
        ['id'=>3,'slug'=>'private-draft','title'=>'Private Draft','status'=>'draft'],
    ],'assets'=>[
        ['id'=>101,'mime'=>'image/png','byte_size'=>2048,'public_ok'=>0],
        ['id'=>102,'mime'=>'image/jpeg','byte_size'=>4096,'public_ok'=>1],
        ['id'=>103,'mime'=>'image/svg+xml','byte_size'=>100,'public_ok'=>1],
    ]],
);
designCheck(substr_count($liveWorkspace,'data-live-workspace-tab=')===8
    &&str_contains($liveWorkspace,'data-live-workspace-panel="pages"')
    &&str_contains($liveWorkspace,'data-live-workspace-panel="components"')
    &&str_contains($liveWorkspace,'data-live-component="text"')
    &&str_contains($liveWorkspace,'data-live-component="container"')
    &&str_contains($liveWorkspace,'data-live-component-search')
    &&str_contains($liveWorkspace,'data-live-component-keywords="faq questions collapsible disclosure"')
    &&str_contains($liveWorkspace,'data-live-component-results')
    &&str_contains($liveEditorJs,'function filterComponents()')
    &&str_contains($liveWorkspace,'data-live-workspace-panel="styles"')
    &&str_contains($liveWorkspace,'data-live-asset-picker')
    &&str_contains($liveWorkspace,'value="101"')
    &&str_contains($liveWorkspace,'href="/?edit=1" aria-current="page"')
    &&str_contains($liveWorkspace,'href="/p/about?edit=1"')
    &&str_contains($liveWorkspace,'href="/admin/page?id=3"')
    &&str_contains($liveWorkspace,'/admin/design/theme-slots?theme=midnight-luxury&amp;page=home')
    &&str_contains($liveWorkspace,'/admin/design/theme-slots/creator-wizard?theme=midnight-luxury'),
    'True editor workspace connects pages, components, sections, layers, images, themes, templates and global styles to real authorities');
designCheck(str_contains($liveWorkspace,'data-live-asset-search')
    &&str_contains($liveWorkspace,'data-live-asset-format')
    &&str_contains($liveWorkspace,'data-live-asset-results role="status"')
    &&str_contains($liveWorkspace,'data-live-asset-usage-check disabled')
    &&str_contains($liveEditorJs,"/admin/design/assets?usage=")
    &&str_contains($liveWorkspace,'data-live-asset-preview alt="Selected private Design Image preview" hidden')
    &&str_contains($liveWorkspace,'value="101" data-live-asset-mime="image/png" data-live-asset-public="no"')
    &&str_contains($liveWorkspace,'value="102" data-live-asset-mime="image/jpeg" data-live-asset-public="yes"')
    &&!str_contains($liveWorkspace,'value="103"')
    &&!str_contains($liveWorkspace,'/admin/design/asset/101'),
    'Live media browser admits only bounded image metadata and does not fetch private previews until selection');
designCheck(str_contains($liveWorkspace,'action="/admin/design/upload?live=1" enctype="multipart/form-data" data-live-image-upload hidden')
    &&str_contains($liveWorkspace,'name="csrf" value="private-csrf"')
    &&str_contains($liveWorkspace,'name="design_image" accept="image/png,image/webp,image/jpeg" required')
    &&str_contains($liveWorkspace,'name="public_use_confirm" value="1"')
    &&str_contains($liveEditorJs,"fetch('/admin/design/upload?live=1'")
    &&str_contains($liveEditorJs,'adultcore-live-design-image-uploaded'),
    'Live upload uses the existing CSRF-protected decorative image authority without automatic layout assignment');
$mediaPageWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],null,'Home','published','private-csrf',true,
    ['assets'=>[['id'=>101,'mime'=>'image/png','byte_size'=>2048,'public_ok'=>0]],'assets_next_before'=>101],
);
designCheck(str_contains($mediaPageWorkspace,'data-live-media-next-before="101"')
    &&str_contains($mediaPageWorkspace,'data-live-media-page-controls hidden')
    &&str_contains($mediaPageWorkspace,'data-live-media-newer disabled')
    &&str_contains($mediaPageWorkspace,'data-live-media-older disabled')
    &&str_contains($liveEditorJs,"fetch('/admin/design/assets'"),
    'Live image pages expose a bounded cursor and progressively enabled authenticated navigation');


$themeWorkspace=\AdultCore\Design\LivePageEditor::render(
    ['revision'=>1,'layout'=>$custom],null,'Home','published','private-csrf',true,
    ['current_slug'=>'home','theme_id'=>'midnight-luxury','theme_page'=>'home','pages'=>[],
        'assets'=>[['id'=>101,'mime'=>'image/png','byte_size'=>2048,'public_ok'=>0]],
        'theme_editor'=>[
            'theme_id'=>'midnight-luxury','page_id'=>'home','revision'=>2,'published_revision'=>1,
            'customization'=>['version'=>1,'theme_id'=>'midnight-luxury','slots'=>[]],
            'assignments'=>[],'defaults'=>[],'package_assets'=>[],
        ],
    ],
);
designCheck(str_contains($themeWorkspace,'data-live-theme-layer-tree')
    &&str_contains($themeWorkspace,'data-live-theme-unified-layer-tree')
    &&str_contains($themeWorkspace,'aria-label="Editable theme artwork in Layers"')
    &&str_contains($themeWorkspace,'data-live-theme-inspector')
    &&str_contains($themeWorkspace,'name="theme_slot_action" value="live-save"')
    &&str_contains($themeWorkspace,'name="live_return" value="home"')
    &&str_contains($themeWorkspace,'data-live-theme-customization')
    &&str_contains($themeWorkspace,'&quot;public_ok&quot;:false')
    &&str_contains($themeWorkspace,'&quot;design_assets_next_before&quot;:null'),
    'Authenticated live editor projects bounded theme state and Design Image metadata into the existing private m40 save authority');
designCheck(str_contains($liveThemeEditorJs,"[data-theme-role][data-canvas-slot-index]")
    &&str_contains($liveThemeEditorJs,'adultcore-live-theme-select')
    &&str_contains($liveThemeEditorJs,'Preview-only demo')
    &&str_contains($liveThemeEditorJs,"['image/png', 'image/webp']")
    &&str_contains($liveThemeEditorJs,'beforeunload')
    &&substr_count($liveThemeEditorJs,'fetch(')===1
    &&str_contains($liveThemeEditorJs,"fetch('/admin/design/assets'")
    &&str_contains($liveThemeEditorJs,"credentials: 'same-origin', redirect: 'error'")
    &&str_contains($liveThemeEditorJs,'themeMediaGeneration')
    &&!str_contains($liveThemeEditorJs,'innerHTML'),
    'Theme-layer enhancement selects real rendered layers, preserves demo/upload policy, and submits through server-owned forms without HTML injection');
designCheck(str_contains($liveEditorJs,'ResizeObserver')&&str_contains($liveEditorJs,'syncToolbarHeight')
    &&str_contains($liveEditorJs,"activateWorkspace('layers')")&&str_contains($liveEditorJs,"setMobilePanel(selected?.kind === 'widget' ? 'inspector' : null)")
    &&str_contains($studioCSS,'.live-editor-workspace-tabs')&&str_contains($studioCSS,'.live-editor-actions'),
    'Responsive editor shell measures its toolbar and supports accessible workspace panels and mobile drawer transitions');
designCheck(str_contains($liveEditorJs,'function addComponent')&&str_contains($liveEditorJs,'function bindColumnDrop')
    &&str_contains($liveEditorJs,'function renderCanvas')&&str_contains($liveEditorJs,'function renderLayers')
    &&str_contains($liveEditorJs,"['Split'")&&str_contains($liveEditorJs,"['Merge'")
    &&str_contains($liveEditorJs,'dataset.liveAddColumns')&&!str_contains($liveEditorJs,'Use the structural builder'),
    'Main live editor owns bounded section, column, component, drag-drop and layer mutations without a builder redirect');
designCheck(str_contains($builder,'function canTransfer')&&str_contains($builder,'function liveColumn')
    &&str_contains($builder,'function canvasDropZone')&&str_contains($builder,'function canvasWidgetTools')
    &&str_contains($studioCSS,'.visual-canvas-drop-active'),'Direct canvas structural editing has validated transfer and drop controls');

$nativeWidgets=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
    ['type'=>'accordion','items'=>[['title'=>'Question <tag>','body'=>'Answer <script>','open'=>true],['title'=>'Second','body'=>"Line one\nLine two",'open'=>false]],'variant'=>'outlined'],
    ['type'=>'callout','title'=>'Note <tag>','body'=>'Body & more','background'=>'plum','align'=>'center']
]]],'gap'=>12]]];
designCheck($layoutClass::decode(json_encode($nativeWidgets,JSON_THROW_ON_ERROR))===$nativeWidgets,'Native widgets round trip');
$widgetMarkup=$renderer::render($nativeWidgets);
designCheck(str_contains($widgetMarkup,'<details open><summary>Question &lt;tag&gt;</summary>')
    &&str_contains($widgetMarkup,'<details><summary>Second</summary>')
    &&str_contains($widgetMarkup,'Answer &lt;script&gt;')
    &&str_contains($widgetMarkup,'structured-callout vl-bg-plum vl-align-center')
    &&str_contains($widgetMarkup,'Body &amp; more')&&!str_contains($widgetMarkup,'<script>'),'Native widgets render safely without scripts');
foreach ([
    ['type'=>'accordion','items'=>[],'variant'=>'plain'],
    ['type'=>'accordion','items'=>array_fill(0,9,['title'=>'Q','body'=>'A','open'=>false]),'variant'=>'plain'],
    ['type'=>'accordion','items'=>[['title'=>'Q','body'=>'A','open'=>'true']],'variant'=>'plain'],
    ['type'=>'accordion','items'=>[['title'=>'Q','body'=>str_repeat('A',2001),'open'=>false]],'variant'=>'plain'],
    ['type'=>'callout','title'=>' ','body'=>'A','background'=>'plum','align'=>'left'],
    ['type'=>'callout','title'=>'Note','body'=>'A','background'=>'url(evil)','align'=>'left'],
    ['type'=>'callout','title'=>'Note','body'=>'A','background'=>'ink','align'=>'left','html'=>'<script>']
] as $badWidget) {
    $bad=$nativeWidgets;$bad['rows'][0]['columns'][0]['elements']=[$badWidget];$rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid native widget rejected');
}
designCheck(\AdultCore\Design\VisualPageTemplates::portable($nativeWidgets)===$nativeWidgets,'Portable templates preserve native text widgets');

$tabCarousel=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
    ['type'=>'tabs','items'=>[['title'=>'First <tag>','body'=>'Body <script>'],['title'=>'Second','body'=>'More']],'variant'=>'outlined'],
    ['type'=>'carousel','items'=>[['asset_id'=>42,'alt'=>'One <tag>'],['asset_id'=>99,'alt'=>'Two']],'height'=>320,'fit'=>'contain']
]]],'gap'=>12]]];
designCheck($layoutClass::decode(json_encode($tabCarousel,JSON_THROW_ON_ERROR))===$tabCarousel,'Tabs and carousel round trip');
$widgetMarkup=$renderer::render($tabCarousel,[42],37);
designCheck(str_contains($widgetMarkup,'data-visual-tabs')&&str_contains($widgetMarkup,'First &lt;tag&gt;')
    &&str_contains($widgetMarkup,'Body &lt;script&gt;')&&!str_contains($widgetMarkup,'<script>')
    &&str_contains($widgetMarkup,'vl-carousel-height-320')&&str_contains($widgetMarkup,'/design/page-asset/37/42')
    &&!str_contains($widgetMarkup,'/design/page-asset/37/99'),'Tabs and carousel rendering escapes text and excludes unapproved images');
designCheck(\AdultCore\Design\VisualLayoutPublication::imageIds($tabCarousel)===[42,99]
    &&\AdultCore\Design\VisualLayoutPublication::imageIds(\AdultCore\Design\VisualPageTemplates::portable($tabCarousel))===[],
    'Carousel image IDs are authorized and removed from portable templates');
foreach ([
    ['type'=>'tabs','items'=>[],'variant'=>'plain'],
    ['type'=>'tabs','items'=>[['title'=>'Tab','body'=>str_repeat('A',2001)]],'variant'=>'plain'],
    ['type'=>'carousel','items'=>[['asset_id'=>42,'alt'=>'One']],'height'=>321,'fit'=>'contain'],
    ['type'=>'carousel','items'=>[['asset_id'=>0,'alt'=>'One']],'height'=>320,'fit'=>'cover'],
    ['type'=>'carousel','items'=>array_fill(0,9,['asset_id'=>42,'alt'=>'One']),'height'=>320,'fit'=>'contain']
] as $invalidWidget) {
    $bad=$tabCarousel;$bad['rows'][0]['columns'][0]['elements']=[$invalidWidget];$rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid tab or carousel refused');
}

$effectLayout=$tabCarousel;
$effectLayout['rows'][0]['effects']=['entrance'=>'fade','duration'=>400,'delay'=>100,'shadow'=>'soft','hover'=>'none'];
$effectLayout['rows'][0]['columns'][0]['elements'][1]['effects']=['entrance'=>'rise','duration'=>600,'delay'=>200,'shadow'=>'glow','hover'=>'lift'];
designCheck($layoutClass::decode(json_encode($effectLayout,JSON_THROW_ON_ERROR))===$effectLayout,'Visual effects round trip');
$effectMarkup=$renderer::render($effectLayout,[42],37);
designCheck(str_contains($effectMarkup,'vl-entrance-fade vl-duration-400 vl-delay-100 vl-shadow-soft vl-hover-none')
    &&str_contains($effectMarkup,'structured-widget-effect vl-entrance-rise vl-duration-600 vl-delay-200 vl-shadow-glow vl-hover-lift')
    &&str_contains($effectMarkup,'/design/page-asset/37/42')&&!str_contains($effectMarkup,'/design/page-asset/37/99')
    &&!str_contains($effectMarkup,'style='),'Bounded visual effects preserve authorization and no-inline-style rendering');
foreach (['entrance'=>'flash','duration'=>201,'delay'=>999,'shadow'=>'url(evil)','hover'=>'rotate(9deg)','css'=>'display:none'] as $key=>$value) {
    $bad=$effectLayout;$bad['rows'][0]['effects'][$key]=$value;$rejected=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid effect field rejected');
}
designCheck(str_contains($studioCSS,'prefers-reduced-motion:reduce')
    &&str_contains($studioCSS,'animation-iteration-count:1')
    &&str_contains($builder,'function effectControls'),'Motion preferences and effect controls supported');

$typographyLayout=$nested;
$typographyLayout['rows'][0]['columns'][0]['elements'][0]['elements'][0]['typography']=[
    'line_height'=>18,'letter_spacing'=>-1,'style'=>'italic','transform'=>'uppercase','decoration'=>'underline'];
designCheck($layoutClass::decode(json_encode($typographyLayout,JSON_THROW_ON_ERROR))===$typographyLayout,'Extended typography round trip');
$typographyMarkup=$renderer::render($typographyLayout,[99,100,42]);
designCheck(str_contains($typographyMarkup,'vl-leading-18 vl-tracking-n1 vl-font-style-italic vl-text-transform-uppercase vl-decoration-underline')
    &&str_contains($typographyMarkup,'Nested &lt;text&gt;')&&!str_contains($typographyMarkup,'style='),'Typography uses bounded classes and preserves source text');
foreach (['line_height'=>23,'letter_spacing'=>-3,'style'=>'url(evil)','transform'=>'none;display:none','decoration'=>'blink','css'=>'color:red'] as $key=>$value) {
    $bad=$typographyLayout;$bad['rows'][0]['columns'][0]['elements'][0]['elements'][0]['typography'][$key]=$value;
    $rejected=false;try {$layoutClass::validate($bad);} catch (RuntimeException) {$rejected=true;}
    designCheck($rejected,'Invalid typography refused');
}
designCheck(str_contains($builder,'function extractTextStyle')&&str_contains($builder,'function allTextWidgets')
    &&str_contains($studioCSS,'.vl-leading-18{line-height:1.8}'),'Reusable text style and extended typography controls');

$linked=$typographyLayout;
$linked['rows'][0]['columns'][0]['elements'][0]['elements'][0]['global_text_style']='heading';
designCheck($layoutClass::decode(json_encode($linked,JSON_THROW_ON_ERROR))===$linked
    &&str_contains($renderer::render($linked,[99]),'vl-global-text-heading'),'Linked text style round trip');
$styles=\AdultCore\Design\GlobalTextStyles::defaults();
$styles['heading']['color']='#123456';
designCheck(str_contains(\AdultCore\Design\GlobalTextStyles::css($styles),'.structured-text.vl-global-text-heading{font-family:Georgia,serif;font-weight:700;color:#123456;line-height:1.2}'),'Global styles generate fixed safe CSS');
$styles['heading']['color']='red;display:none';
$refused=false;try {\AdultCore\Design\GlobalTextStyles::validate($styles);} catch (RuntimeException) {$refused=true;}
designCheck($refused,'Invalid global CSS rejected');
$linked['rows'][0]['columns'][0]['elements'][0]['elements'][0]['global_text_style']='custom-css';
$refused=false;try {$layoutClass::validate($linked);} catch (RuntimeException) {$refused=true;}
designCheck($refused,'Unknown linked style rejected');

$paletteLayout=$typographyLayout;
$paletteLayout['rows'][0]['global_background']='surface';
$paletteLayout['rows'][0]['columns'][0]['elements'][0]['elements'][0]['global_color']='accent';
designCheck($layoutClass::decode(json_encode($paletteLayout,JSON_THROW_ON_ERROR))===$paletteLayout,'Global palette links round trip');
$paletteMarkup=$renderer::render($paletteLayout,[99]);
designCheck(str_contains($paletteMarkup,'vl-global-bg-surface')&&str_contains($paletteMarkup,'vl-global-color-accent'),'Global palette classes render');
$palette=\AdultCore\Design\GlobalColors::defaults();$palette['accent']='#123456';
designCheck(str_contains(\AdultCore\Design\GlobalColors::css($palette),'.structured-text.vl-global-color-accent{color:#123456}'),'Global palette CSS uses fixed selectors');
$palette['accent']='red;display:none';$refused=false;
try {\AdultCore\Design\GlobalColors::validate($palette);} catch (RuntimeException) {$refused=true;}
designCheck($refused,'Unsafe palette values refused');
$paletteLayout['rows'][0]['global_background']='unknown';$refused=false;
try {$layoutClass::validate($paletteLayout);} catch (RuntimeException) {$refused=true;}
designCheck($refused,'Unknown palette role refused');

$backgroundLayout=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
    ['type'=>'text','text'=>'Background fixture','size'=>24,'align'=>'left']
]]],'gap'=>12,'background_asset_id'=>42,'background_gradient'=>['from'=>'#123456','to'=>'#654321','angle'=>135],
    'background_position'=>['x'=>25,'y'=>75],'background_overlay'=>['color'=>'#abcdef','opacity'=>40]]]];
designCheck($layoutClass::decode(json_encode($backgroundLayout,JSON_THROW_ON_ERROR))===$backgroundLayout,'Advanced background settings round trip');
$backgroundMarkup=$renderer::render($backgroundLayout,[42],37);
designCheck(str_contains($backgroundMarkup,'vl-gradient-123456-654321-135')
    &&str_contains($backgroundMarkup,'vl-bg-x-25 vl-bg-y-75')
    &&str_contains($backgroundMarkup,'vl-overlay-abcdef vl-overlay-opacity-40')
    &&str_contains($backgroundMarkup,'/design/page-asset/37/42')&&!str_contains($backgroundMarkup,'style='),'Advanced backgrounds use bounded classes and authorized images');
designCheck(!str_contains($renderer::render($backgroundLayout,[],37),'/design/page-asset/37/42')
    &&\AdultCore\Design\VisualLayoutPublication::imageIds($backgroundLayout)===[42],'Background authorization unaffected');
$backgroundCss=$renderer::colorsCss($backgroundLayout);
designCheck(str_contains($backgroundCss,'linear-gradient(135deg,#123456,#654321)')
    &&str_contains($backgroundCss,'.structured-row-overlay.vl-overlay-abcdef{background-color:#abcdef}'),'Safe gradient and overlay CSS');
foreach ([
    ['background_gradient'=>['from'=>'url(evil)','to'=>'#654321','angle'=>135]],
    ['background_gradient'=>['from'=>'#123456','to'=>'#654321','angle'=>1]],
    ['background_position'=>['x'=>23,'y'=>75]],
    ['background_position'=>['x'=>25,'y'=>105]],
    ['background_overlay'=>['color'=>'#abcdef','opacity'=>101]],
    ['background_overlay'=>['color'=>'red;display:none','opacity'=>40]]
] as $invalidBackground) {
    $bad=$backgroundLayout;$bad['rows'][0]=array_replace($bad['rows'][0],$invalidBackground);
    $refused=false;try {$layoutClass::validate($bad);} catch (RuntimeException) {$refused=true;}
    designCheck($refused,'Invalid background setting refused');
}
$portableBackground=\AdultCore\Design\VisualPageTemplates::portable($backgroundLayout);
designCheck(!isset($portableBackground['rows'][0]['background_asset_id'],$portableBackground['rows'][0]['background_position'])
    &&$portableBackground['rows'][0]['background_gradient']===$backgroundLayout['rows'][0]['background_gradient']
    &&$portableBackground['rows'][0]['background_overlay']===$backgroundLayout['rows'][0]['background_overlay'],
    'Portable background retains decorative colors but omits installation-specific image settings');

$memberWidgets=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
    ['type'=>'member_links','title'=>'Member <tag>','body'=>'Account & help','actions'=>['join','login','account','library','recover'],'background'=>'ink','align'=>'center'],
    ['type'=>'benefits','title'=>'Information','items'=>['First <tag>','Second & more'],'variant'=>'check']
]]],'gap'=>12]]];
designCheck($layoutClass::decode(json_encode($memberWidgets,JSON_THROW_ON_ERROR))===$memberWidgets,'Membership widget round trip');
$memberMarkup=$renderer::render($memberWidgets);
designCheck(str_contains($memberMarkup,'href="/join"')&&str_contains($memberMarkup,'href="/members/login"')
    &&str_contains($memberMarkup,'href="/members"')&&str_contains($memberMarkup,'href="/members/library"')
    &&str_contains($memberMarkup,'href="/members/recover"')&&str_contains($memberMarkup,'Member &lt;tag&gt;')
    &&str_contains($memberMarkup,'First &lt;tag&gt;')&&!str_contains($memberMarkup,'<form'),'Membership widgets expose only existing navigation and escaped text');
foreach ([['join','join'],[],['logout'],['https://external.example']] as $actions) {
    $bad=$memberWidgets;$bad['rows'][0]['columns'][0]['elements'][0]['actions']=$actions;$refused=false;
    try {$layoutClass::validate($bad);} catch (RuntimeException) {$refused=true;}
    designCheck($refused,'Invalid membership action refused');
}
designCheck(\AdultCore\Design\VisualPageTemplates::portable($memberWidgets)===$memberWidgets,'Membership widgets are portable data');

$bundleClass=\AdultCore\Design\SiteDesignBundle::class;
$bundle=['version'=>1,'layouts'=>[['scope'=>'home','name'=>'Homepage','layout'=>$memberWidgets]],
    'colors'=>\AdultCore\Design\GlobalColors::defaults(),'text_styles'=>\AdultCore\Design\GlobalTextStyles::defaults()];
designCheck($bundleClass::decode($bundleClass::encode($bundle))===$bundle,'Portable site design bundle round trip');
foreach ([
    array_replace($bundle,['version'=>2]),
    array_replace($bundle,['layouts'=>[$bundle['layouts'][0],$bundle['layouts'][0]]]),
    array_replace($bundle,['layouts'=>[['scope'=>'page/../admin','name'=>'Bad','layout'=>$memberWidgets]]]),
    array_replace($bundle,['layouts'=>[['scope'=>'home','name'=>'Bad','layout'=>$backgroundLayout]]]),
    array_replace($bundle,['accounts'=>[]])
] as $invalidBundle) {
    $refused=false;try {$bundleClass::validate($invalidBundle);} catch (RuntimeException) {$refused=true;}
    designCheck($refused,'Invalid or nonportable bundle rejected');
}
$refused=false;try {$bundleClass::decode(str_repeat(' ',1048577));} catch (RuntimeException) {$refused=true;}
designCheck($refused,'Oversized site bundle refused');
echo "Passed $checks visual-design safety checks.\n";
