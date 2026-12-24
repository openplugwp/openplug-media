// OPMedia: replacing files, files nobody uses, SVGs, folders, and who can do what.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { Browser, check, finish, form, path, php as run, settingsPages, suite, uninstall, url, wp } from './lib.mjs';
import { hard } from './hard.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-media';
const POST = '/wp-admin/admin-post.php';
const uploads = `${path}/wp-content/uploads`;
const b64 = (text) => `base64_decode('${Buffer.from(text).toString('base64')}')`;
const php = (code) => run(`\\OpenPlug\\Media\\load_admin();$M='\\OpenPlug\\Media'.chr(92);global $wpdb;$p=$wpdb->prefix;$say=function($r){return is_wp_error($r)?$r->get_error_message():$r;};${code}`);
const search = `call_user_func($M.'start_search');for($i=0;$i<200&&call_user_func($M.'job');$i++)call_user_func($M.'step',5);`;
const temp = mkdtempSync(`${tmpdir()}/openplug-media-`);
const guest = new Browser();
const admin = new Browser();
await admin.login();
run(`update_option('openplug_media',array('folders'=>1,'svg'=>1,'svg_roles'=>array('administrator'),'keep'=>'30','_setup'=>'done'));return 1;`);
await settingsPages(admin, PAGE, 'openplug_media');
await suite(admin, 'openplug-media', { old: 'upload.php' });

/** Makes a picture of one color, and gives its path. */
const picture = (name, w, h, color, kind = 'jpeg') => {
  execFileSync('php', ['-r', `$i=imagecreatetruecolor(${w},${h});imagefill($i,0,0,${color});imagesetpixel($i,1,1,255);image${kind}($i,'${temp}/${name}');`]);
  return `${temp}/${name}`;
};
const add = (file) => Number(wp('media', 'import', file, '--porcelain').split('\n').pop());
const about = (id) => php(`$n=array();$d=dirname(get_attached_file(${id},true));foreach(call_user_func($M.'names_of',${id}) as $k=>$s)$n[$k]=array($s,is_file("$d/$k")?md5_file("$d/$k"):'');return array('url'=>wp_get_attachment_url(${id}),'names'=>$n,'meta'=>wp_get_attachment_metadata(${id}),'folder'=>$d,'status'=>get_post_status(${id}));`);
const color = (file) => execFileSync('php', ['-r', `$i=imagecreatefromstring(file_get_contents('${file}'));$c=imagecolorsforindex($i,imagecolorat($i,(int)(imagesx($i)/2),(int)(imagesy($i)/2)));echo $c['red']>128?'red':'blue';`], { encoding: 'utf8' });
const RED = 0xff0000;
const BLUE = 0x0000ff;

// Replacing: other proportions, and every old address opens the new picture.
const one = add(picture('photo.jpg', 3000, 2000, RED));
const before = about(one);
const swap = (id, file, mime) => php(`return $say(call_user_func($M.'replace_file',${id},'${file}','${mime}'));`);
const base = before.url.replace(/[^/]+$/, '');
check('replaced', swap(one, picture('new.jpg', 1200, 1900, BLUE), 'image/jpeg') === true);
const after = about(one);
const old = Object.keys(before.names);
check('same address', after.url === before.url && old.length > 5, after.url);
check('every old address opens the new picture', old.every((n) => existsSync(`${before.folder}/${n}`) && color(`${before.folder}/${n}`) === 'blue'), old.filter((n) => !existsSync(`${before.folder}/${n}`) || color(`${before.folder}/${n}`) !== 'blue'));
check('and the server gives it', (await Promise.all(old.map((n) => guest.open(base + n)))).every((r) => r.status === 200 && /^image/.test(r.headers.get('content-type'))));
const shown = php(`return array(wp_get_attachment_image(${one},'large'),wp_filter_content_tags('<img class="wp-image-${one}" src="'.wp_get_attachment_url(${one}).'">'));`);
check('browsers ask for it again', shown.every((h) => /\.jpg\?v=\w+"/.test(h)), shown);
swap(one, picture('third.jpg', 500, 400, RED), 'image/jpeg');
check('put back once', php(`return $say(call_user_func($M.'put_back',${one}));`) === true && Object.keys(about(one).names).every((n) => color(`${before.folder}/${n}`) === 'blue'));
check('put back twice: as it was, byte by byte', php(`return $say(call_user_func($M.'put_back',${one}));`) === true && JSON.stringify(about(one).names) === JSON.stringify(before.names) && JSON.stringify(about(one).meta) === JSON.stringify(before.meta));
const files = () => execFileSync('find', [uploads, '-type', 'f'], { encoding: 'utf8' }).split('\n').filter((f) => /photo/.test(f)).sort().join();
check('nothing is left over', files().split(',').length === old.length && /no longer kept/.test(php(`return $say(call_user_func($M.'put_back',${one}));`)), files());
check('a PNG becomes a JPEG at the same address', swap(one, picture('p.png', 800, 600, BLUE, 'png'), 'image/png') === true && php(`return wp_get_image_mime(get_attached_file(${one}));`) === 'image/jpeg');
php(`return $say(call_user_func($M.'put_back',${one}));`);
writeFileSync(`${temp}/doc.pdf`, '%PDF-1.4\n%%EOF');
check('another kind is refused, and nothing changes', /with another ending/.test(swap(one, `${temp}/doc.pdf`, 'application/pdf')) && JSON.stringify(about(one).names) === JSON.stringify(before.names));
writeFileSync(`${temp}/bad.jpg`, 'not a picture');
check('a damaged picture is refused, and nothing changes', /can't open/.test(swap(one, `${temp}/bad.jpg`, 'image/jpeg')) && JSON.stringify(about(one).names) === JSON.stringify(before.names));
const twin = php(`$id=wp_insert_attachment(array('post_title'=>'Twin','post_mime_type'=>'image/jpeg','post_status'=>'inherit'));foreach(array('_wp_attached_file','_wp_attachment_metadata') as $k)update_post_meta($id,$k,get_post_meta(${one},$k,true));return $id;`);
swap(one, picture('fourth.jpg', 700, 700, BLUE), 'image/jpeg');
check('its translation knows the new measures', about(twin).meta.width === 700, about(twin).meta.width);
php(`call_user_func($M.'put_back',${one});return 1;`);

// From the page.
const page = `/wp-admin/upload.php?page=openplug-media-replace&file=${one}`;
const replaceAt = php(`return call_user_func($M.'replace_url',${one});`);
const send = async (browser, file, name, type) => {
  const data = new FormData();
  for (const [k, v] of form((await admin.open(replaceAt)).text, 'openplug_media_replace')) data.append(k, v);
  data.append('new', new Blob([readFileSync(file)], { type }), name);
  return browser.follow(await browser.post(POST, data));
};
const sent = await send(admin, picture('page.jpg', 900, 900, BLUE), 'page.jpg', 'image/jpeg');
check('replaced from the page', sent.status === 200 && color(`${before.folder}/photo.jpg`.replace('photo.jpg', old[0])) === 'blue', [page, sent.status]);
writeFileSync(`${temp}/shell.jpg`, '<?php echo 1;');
await send(admin, `${temp}/shell.jpg`, 'shell.php', 'image/jpeg');
await send(admin, `${temp}/shell.jpg`, 'shell.jpg', 'image/jpeg');
check('a program does not enter', color(`${before.folder}/${old[0]}`) === 'blue' && !execFileSync('find', [uploads, '-name', 'shell*'], { encoding: 'utf8' }));
wp('user', 'create', 'opmed', 'opmed@example.test', '--role=author', '--user_pass=opmed');
const author = new Browser();
await author.login('opmed', 'opmed');
const strange = await send(author, picture('mine.jpg', 90, 90, RED), 'mine.jpg', 'image/jpeg');
check('authors do not replace the files of others', strange.status === 403 && color(`${before.folder}/${old[0]}`) === 'blue', strange.status);
php(`call_user_func($M.'put_back',${one});$wpdb->delete($wpdb->posts,array('ID'=>${twin}));$wpdb->delete($wpdb->postmeta,array('post_id'=>${twin}));return 1;`);

// Files nobody uses. Each of these is used in another way: none may be called unused.
const ways = {
  block: (id, u) => `wp_insert_post(wp_slash(array('post_title'=>'B','post_status'=>'publish','post_content'=>'<!-- wp:cover {"id":${id}} --><div></div><!-- /wp:cover -->')))`,
  address: (id, u) => `wp_insert_post(array('post_title'=>'A','post_status'=>'draft','post_content'=>'<a href="${u}">x</a>'))`,
  size: (id, u) => `wp_insert_post(array('post_title'=>'S','post_status'=>'publish','post_content'=>'<img src="${u.replace('.jpg', '-300x200.jpg')}">'))`,
  relative: (id, u) => `wp_insert_post(array('post_title'=>'R','post_status'=>'private','post_content'=>'<style>.a{background:url(${new URL(u).pathname})}</style>'))`,
  webp: (id, u) => `wp_insert_post(array('post_title'=>'W','post_status'=>'publish','post_content'=>'<img src="${u}.webp">'))`,
  gallery: (id) => `wp_insert_post(array('post_title'=>'G','post_status'=>'publish','post_content'=>'[gallery ids="${id},999999"]'))`,
  thumbnail: (id) => `set_post_thumbnail(wp_insert_post(array('post_title'=>'T','post_status'=>'publish')),${id})`,
  acf: (id) => `add_post_meta(wp_insert_post(array('post_title'=>'F','post_status'=>'publish')),'rows_0_hero_image','${id}')`,
  elementor: (id, u) => `add_post_meta(wp_insert_post(array('post_title'=>'E','post_status'=>'publish')),'_elementor_data',wp_slash('[{"settings":{"image":{"url":"${u.replaceAll('/', '\\\\/')}","id":${id}}}}]'))`,
  product: (id) => `add_post_meta(wp_insert_post(array('post_title'=>'P','post_status'=>'publish')),'_product_image_gallery','${id},888888')`,
  list: (id) => `add_post_meta(wp_insert_post(array('post_title'=>'L','post_status'=>'publish')),'slider',array('slides'=>array(array('image'=>array('id'=>${id})))))`,
  logo: (id) => `set_theme_mod('custom_logo',${id})`,
  icon: (id) => `update_option('site_icon',${id})`,
  widget: (id, u) => `update_option('widget_block',array(5=>array('content'=>'<img src="${u}">'),'_multiwidget'=>1))`,
  term: (id) => `add_term_meta(1,'thumbnail_id',${id})`,
  user: (id, u) => `add_user_meta(1,'avatar_url','${u}')`,
  table: (id, u) => `$wpdb->query("CREATE TABLE {$p}opm_slides (id INT, html TEXT)").$wpdb->insert("{$p}opm_slides",array('id'=>1,'html'=>'<img src="${u}">'))`,
  accent: (id, u) => `wp_insert_post(array('post_title'=>'U','post_status'=>'publish','post_content'=>'<img src="${encodeURI(u)}">'))`,
};
const ids = {};
for (const way of Object.keys(ways)) ids[way] = add(picture(way === 'accent' ? 'caffè è.jpg' : `use-${way}.jpg`, 600, 400, RED));
const free = add(picture('nobody.jpg', 600, 400, RED));
const maybe = add(picture('maybe.jpg', 600, 400, RED));
const late = ['term', 'user', 'field', 'post', 'option'].map((n) => add(picture(`late-${n}.jpg`, 600, 400, RED)));
const urls = php(`$r=array();foreach(json_decode('${JSON.stringify({ ...ids, free })}',true) as $k=>$id)$r[$k]=wp_get_attachment_url($id);return $r;`);
php(`${Object.entries(ways).map(([way, code]) => `${code(ids[way], urls[way])};`).join('\n')}update_option('opm_number','${maybe}');return 1;`);
const found = php(`${search}$r=array();foreach(array('unused','doubtful') as $w)$r[$w]=array_map('intval',array_column(call_user_func($M.'found_files',$w,1,500),'media'));return $r;`);
check('no file in use is called unused', Object.entries(ids).every(([, id]) => !found.unused.includes(id)), Object.entries(ids).filter(([, id]) => found.unused.includes(id)).map(([w]) => w));
check('those nobody uses are found', [free, ...late].every((id) => found.unused.includes(id)), JSON.stringify(found));
check('a number that may be of a file is a doubt', found.doubtful.includes(maybe) && !found.unused.includes(maybe), JSON.stringify(found));
check('it says where', /T/.test(JSON.stringify(php(`return call_user_func($M.'places_of',${ids.thumbnail});`))));

// Between the search and the click, somebody has used some of them.
const aside = (list) => php(`return $say(call_user_func($M.'set_aside_many',array(${list})));`);
php(`$at=time()-900;$s=get_option('openplug_media_scan');$s['time']=$at;update_option('openplug_media_scan',$s);$wpdb->query("UPDATE $wpdb->posts SET post_modified_gmt='2026-01-01 00:00:00'");
  add_term_meta(1,'hero_image_id',${late[0]});add_user_meta(1,'photo',${late[1]});$q=$wpdb->get_var("SELECT ID FROM $wpdb->posts WHERE post_title='T'");add_post_meta($q,'banner_image',${late[2]});wp_insert_post(array('post_title'=>'Late','post_status'=>'publish','post_content'=>'<img class="wp-image-${late[3]}">'));update_option('late_logo',${late[4]});return 1;`);
const tried = aside([free, ...late].join());
check('what was used meanwhile stays', JSON.stringify(tried.done) === JSON.stringify([free]) && late.every((id) => /uses it now/.test(tried.kept[id] ?? '')), JSON.stringify([late, tried]));
const doubt = aside(String(maybe));
check('a doubt can be set aside by who knows', doubt.done?.includes(maybe), JSON.stringify(doubt));
const inUse = aside(Object.values(ids).join());
check('files in use can not', inUse.done?.length === 0, JSON.stringify(inUse));
const gone = await guest.open(urls.free);
const listing = await guest.open('/wp-content/uploads/openplug-media-old/');
check('set aside: its address stops opening, and nobody finds the copy', gone.status === 404 && !/\d+-[a-z0-9]{20}/.test(listing.text), [gone.status, listing.status, listing.text.slice(0, 200)]);
check('and it comes back', php(`return $say(call_user_func($M.'put_back',${free}));`) === true && (await guest.open(urls.free)).status === 200 && about(free).status !== 'trash');
php(`${search}return 1;`);
aside(String(free));
const again = add(picture('nobody.jpg', 600, 400, BLUE));
const taken = php(`return array(wp_get_attachment_url(${again}),$say(call_user_func($M.'put_back',${free})));`);
check('a new file with its name is not overwritten', taken[0] !== urls.free || /taken its place/.test(taken[1]), JSON.stringify(taken));
const again2 = about(again);
php(`$k=get_post_meta(${free},'_openplug_media_kept',true);if($k){$k[count($k)-1]['time']=1;update_post_meta(${free},'_openplug_media_kept',$k);}call_user_func($M.'tidy');return 1;`);
check('after the time chosen it goes, the new one stays', JSON.stringify(about(again).names) === JSON.stringify(again2.names) && Object.values(again2.names).every(([, sum]) => sum), JSON.stringify(about(again).status));

// SVG: what is dangerous does not enter, drawings stay whole.
const svg = (inside, more = '') => `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 20" ${more}>${inside}<path d="M0 0h9"/></svg>`;
const clean = (text) => php(`return call_user_func($M.'clean_svg',${b64(text)});`);
const danger = /script|onload|onclick|javascript|evil|foreignObject|iframe|ENTITY|\/etc\/|@import/i;
const attacks = {
  script: svg('<script>alert(1)</script>'),
  'script with a prefix': `<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script><s:path d="M0 0"/></s:svg>`,
  event: svg('', 'onload="alert(1)"'),
  link: svg('<a href="javascript:alert(1)"><path d="M0 0"/></a>'),
  'hidden link': svg('<a xlink:href="java&#10;script:alert(1)"><path d="M0 0"/></a>'),
  html: svg('<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="//evil.test"/></foreignObject>'),
  entity: `<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>${svg('<text>&x;</text>')}`,
  'entity of script': `<!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]>${svg('&x;')}`,
  outside: svg('<use href="https://evil.test/a.svg#x"/><image href="https://evil.test/a.png"/>'),
  'data page': svg('<use href="data:image/svg+xml;base64,PHN2Zy8+#x"/><image href="data:image/svg+xml;base64,evil"/>'),
  styles: svg('<style>@import "//evil.test";</style><path style="fill:url(//evil.test)" d="M0 0"/>'),
  'styles in code': svg('<style>a{background:\\75rl(//evil.test)}</style>'),
  animation: svg('<path id="a" d="M0 0"><animate attributeName="href" values="javascript:alert(1)"/><set attributeName="onclick" to="alert(1)"/></path>'),
  comment: svg('<!--><script>alert(1)</script><!-- -->'),
  cdata: svg('<style><![CDATA[</style><script>alert(1)</script>]]></style>'),
};
for (const [name, text] of Object.entries(attacks)) {
  const out = clean(text);
  check(`SVG: ${name}`, out === null || !danger.test(out), out);
}
const drawing = svg('<defs><linearGradient id="g"><stop offset="0" stop-color="red"/></linearGradient></defs><style>.a{fill:url(#g)}</style><use xlink:href="#g"/><g clip-path="url(#c)"><text x="1">Caffè &amp; tè</text></g>');
const drawn = clean(`<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/x.dtd"><!-- made by a program -->${drawing}`);
check('SVG: a drawing stays whole', ['viewBox="0 0 10 20"', 'linearGradient id="g"', 'stop-color="red"', '.a{fill:url(#g)}', 'href="#g"', 'clip-path="url(#c)"', 'Caffè &amp; tè'].every((s) => drawn?.includes(s)), drawn);
check('SVG: letters of another kind and compressed files are refused', php(`return array(call_user_func($M.'clean_svg',"\\xff\\xfe<\\0s\\0v\\0g\\0"),call_user_func($M.'clean_svg',gzencode('<svg/>')),call_user_func($M.'clean_svg','<html/>'));`).every((x) => x === null));
const upload = async (browser, name, text) => {
  const nonce = (await browser.open('/wp-admin/media-new.php')).text.match(/"_wpnonce":"(\w+)"/)?.[1];
  const data = new FormData();
  for (const [k, v] of Object.entries({ action: 'upload-attachment', _wpnonce: nonce, name })) data.append(k, v);
  data.append('async-upload', new Blob([text], { type: 'image/svg+xml' }), name);
  return JSON.parse((await browser.post('/wp-admin/async-upload.php', data)).text);
};
const drew = await upload(admin, 'drawing.svg', svg('<script>alert(1)</script>', 'onload="x()"'));
check('SVG: uploaded clean, with its measures', drew.success && !danger.test(readFileSync(`${uploads}/${drew.data.url.split('/uploads/')[1]}`, 'utf8')) && drew.data.width === 10 && drew.data.height === 20, JSON.stringify(drew).slice(0, 300));
check('SVG: not for every role', (await upload(author, 'no.svg', drawing)).success === false);

// Folders.
const boxes = php(`$a=call_user_func($M.'add_folder','Works');$b=call_user_func($M.'add_folder','Inside',$a);call_user_func($M.'put_in',array(${free},${one}),$b);$r=array($a,$b,$say(call_user_func($M.'change_folder',$a,null,$b)),call_user_func($M.'folder_of',${one}));call_user_func($M.'delete_folder',$a);$r[]=get_post_status(${one});$r[]=count(call_user_func($M.'folders'));return $r;`);
check('a folder does not go inside itself', typeof boxes[2] === 'string' && boxes[3] === boxes[1], JSON.stringify(boxes));
check('deleting a folder keeps its files', boxes[4] !== 'trash' && existsSync(`${before.folder}/${old[0]}`), JSON.stringify(boxes));

for (const action of ['replace', 'back', 'search', 'stop', 'aside', 'return', 'delete', 'import', 'clean']) check(`${action} needs its key`, (await admin.post(POST, { action: `openplug_media_${action}`, file: one })).status === 403);
check('the page is not for authors', (await author.open(PAGE)).status === 403);
for (const tab of ['unused', 'aside', 'settings']) check(`the page opens: ${tab}`, !/critical error/.test((await admin.open(`${PAGE}&tab=${tab}`)).text));

hard({ php, picture, add, about, search });

// Leaving: files set aside come back, the old ones go.
php(`${search}return 1;`);
const lone = add(picture('lonely.jpg', 600, 400, RED));
const robbed = add(picture('robbed.jpg', 600, 400, RED));
const whole = about(robbed);
php(`${search}return 1;`);
check('set aside before leaving', aside(String(lone)).done?.includes(lone));
const place = php(`return wp_get_attachment_url(${lone});`);
check('and another', aside(String(robbed)).done?.includes(robbed));
writeFileSync(`${whole.folder}/robbed.jpg`, 'another file has its name by now');
const left = uninstall('openplug-media');
check('nothing left', left.length === 0, left);
check('what was set aside is back', (await guest.open(place)).status === 200 && run(`return get_post(${lone})->post_status;`) === 'inherit');
const moved = run(`$f=get_attached_file(${robbed});return array(md5_file($f),wp_get_attachment_url(${robbed}),wp_get_attachment_image_src(${robbed},'thumbnail')[0],get_post(${robbed})->post_status);`);
check('also when its name was taken: whole, in a folder of its own, and the new file stays', moved[0] === whole.names['robbed.jpg'][1] && moved[3] === 'inherit' && (await guest.open(moved[1])).status === 200 && (await guest.open(moved[2])).status === 200 && /by now/.test(readFileSync(`${whole.folder}/robbed.jpg`, 'utf8')), JSON.stringify(moved));
check('no old copies', !existsSync(`${uploads}/openplug-media-old`) || !readdirSync(`${uploads}/openplug-media-old`).length);
execFileSync('rm', ['-rf', temp]);
finish('media');
