// Harder cases: ways to hide a program in an SVG, files used in ways that are easy to miss, and work stopped halfway. Called by test.mjs.
import { existsSync, readFileSync } from 'node:fs';
import { check, wp } from './lib.mjs';

export function hard({ php, picture, add, about, search }) {
  const b64 = (text) => `base64_decode('${Buffer.from(text).toString('base64')}')`;
  const clean = (text) => php(`return call_user_func($M.'clean_svg',${b64(text)});`);
  const svg = (inside) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9">${inside}<path d="M0 0h9"/></svg>`;

  // SVG: no address of others gets through, also where the browser reads what we would not.
  const hidden = {
    'a word cut in two': svg('<style>@im<![CDATA[port "//evil.test/a.css";]]></style>'),
    'an address cut in two': svg('<style>path{fill:u<![CDATA[rl(//evil.test/a)]]>}</style>'),
    'a comment between quotes': svg('<style>a{content:"/*"} path{fill:url(//evil.test/a)} b{content:"*/"}</style>'),
    'a comment between single quotes': svg(`<style>a{content:'/*'} @import url(//evil.test/a); b{content:'*/'}</style>`),
    'a comment in an attribute': svg(`<path style="font-family:'/*';fill:url(//evil.test/a);stroke:'*/'" d="M0 0h9"/>`),
  };
  for (const [name, text] of Object.entries(hidden)) check(`SVG: ${name}`, !/evil/.test(clean(text) ?? ''), clean(text));
  const named = clean('<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/x.dtd" [<!ENTITY ns_svg "http://www.w3.org/2000/svg"><!ENTITY st0 "fill:red">]><svg xmlns="&ns_svg;" viewBox="0 0 9 9"><path style="&st0;" d="M0 0h9"/></svg>');
  check('SVG: the short names of Illustrator are written in full', named?.includes('xmlns="http://www.w3.org/2000/svg"') && named.includes('style="fill:red"'), named);
  const bomb = php(`return call_user_func($M.'clean_svg','<!DOCTYPE svg [<!ENTITY a "'.str_repeat('x',200).'">]>${svg(`<text>'.str_repeat('&a;',300000).'</text>`)}');`); // Too long to be sent whole.
  check('SVG: names that would fill the memory are refused', bomb === null);
  const hides = clean(`<!DOCTYPE svg [<!ENTITY a "//evil.test/"><!ENTITY b "java"><!ENTITY c "script:alert(1)">]>${svg('<a href="&b;&c;"><path style="fill:url(&a;)" d="M0 0"/></a>')}`);
  check('SVG: nothing hides behind a name', hides === null || !/evil|javascript/.test(hides), hides);

  const dirty = svg('<script>alert(1)</script>');
  const harm = (file) => /script/.test(readFileSync(file, 'utf8'));
  const app = php(`$a=apply_filters('wp_handle_upload',(function(){$b=wp_upload_bits('app.svg',null,${b64(dirty)});return array('file'=>$b['file'],'url'=>$b['url'],'type'=>'image/svg+xml');})(),'upload');$b=wp_upload_bits('app-bad.svg',null,${b64('<svg><path></svg>')});return array($a['file'],$b);`);
  check('SVG: clean also when it comes from an app', !harm(app[0]), app[0]);
  check('SVG: one that can not be cleaned does not stay', Boolean(app[1].error) && !existsSync(`${app[0].replace(/[^/]+$/, '')}app-bad.svg`), JSON.stringify(app[1]));
  const old = php(`$u=wp_upload_dir()['path'];$row=function($n) use($u){return wp_insert_attachment(array('post_title'=>$n,'post_mime_type'=>'image/svg+xml','post_status'=>'inherit'),"$u/before.svg");};
    \\OpenPlug\\Media\\settings()->update(array('svg'=>0));file_put_contents("$u/before.svg",${b64(dirty)});$a=$row('Before');file_put_contents("$u/plain.svg",${b64(svg(''))});$c=wp_insert_attachment(array('post_title'=>'Plain','post_mime_type'=>'image/svg+xml','post_status'=>'inherit'),"$u/plain.svg");\\OpenPlug\\Media\\settings()->update(array('svg'=>1));
    $b=$row('Before, in another language');$r=array('file'=>"$u/before.svg",'plain'=>"$u/plain.svg",'left'=>strpos(file_get_contents("$u/before.svg"),'script')!==false,'before'=>count(call_user_func($M.'unclean_svgs')));
    $r['replaced']=$say(call_user_func($M.'replace_file',$c,"$u/before.svg",'image/svg+xml'));$r['cleaned']=call_user_func($M.'clean_library')['cleaned'];$r['kept']=count(call_user_func($M.'kept',$a))+count(call_user_func($M.'kept',$b));$r['after']=count(call_user_func($M.'unclean_svgs'));
    foreach(array($a,$b) as $one)call_user_func($M.'kept',$one)&&$r['back']=$say(call_user_func($M.'put_back',$one));$r['again']=count(call_user_func($M.'unclean_svgs'));return $r;`);
  check('SVG: a translation does not change the file of before without keeping it', old.left === true, JSON.stringify(old));
  check('SVG: one never cleaned is cleaned when it takes the place of another', old.replaced === true && !harm(old.plain), JSON.stringify(old));
  check('SVG: a file of two languages is cleaned once, and put back for both', old.cleaned === 1 && old.kept === 1 && old.after === 0 && old.back === true && old.again === 2 && harm(old.file), JSON.stringify(old));

  // Used in ways easy to miss.
  const table = (name, column, value) => `$wpdb->query("CREATE TABLE {$p}${name} (id INT AUTO_INCREMENT PRIMARY KEY, ${column})");$wpdb->insert("{$p}${name}",array('${column.split(' ')[0]}'=>${value}));`;
  const page = (content) => `$page(${content});`;
  const meta = (key, value) => `add_post_meta($page('x'),'${key}',${value});`;
  const ways = {
    'an address with double slashes for JSON in JSON': meta('_elementor_data', `wp_slash(wp_json_encode(array('icon'=>wp_json_encode(array('url'=>$u)))))`),
    'JSON written as an address': page(`'[my_team values="'.rawurlencode(wp_json_encode(array(array('photo'=>(string)$id)))).'"]'`),
    'HTML in code': page(`'[vc_raw_html]'.base64_encode(rawurlencode('<img src="'.$u.'">')).'[/vc_raw_html]'`),
    'a number with a size': page(`'[one_image image_id="'.$id.'|full"]'`),
    'a very long gallery': page(`'[gallery ids="'.implode(',',range(900001,900400)).','.$id.'"]'`),
    'a very long field': meta('_product_image_gallery', `implode(',',range(900001,900400)).','.$id`),
    'numbers with spaces': meta('home_images', `'999991 '.$id.' 999992'`),
    'numbers with semicolons': meta('home_images', `'999991;'.$id`),
    'the cover of a song': `set_post_thumbnail(wp_insert_attachment(array('post_title'=>'Song','post_mime_type'=>'audio/mpeg','post_status'=>'inherit'),'2024/01/song.mp3'),$id);`,
    'a link to its page': page(`'<a href="'.get_permalink($id).'">see</a>'`),
    'a table with log in its name': table('opm_logos', 'html TEXT', `'<img src="'.$u.'">'`),
    'a table with its path': table('opm_teams', 'picture VARCHAR(200)', `get_post_meta($id,'_wp_attached_file',true)`),
    'a table with its number': table('opm_agents', 'avatar_image_id INT', '$id'),
    'a table with lists': table('opm_grids', 'conf LONGTEXT', `serialize(array('items'=>array(array('image'=>$id))))`),
    'a table with a folder it knows': table('opm_slider', 'params LONGTEXT', `'{"image":"$upload$\\/'.str_replace('/','\\/',get_post_meta($id,'_wp_attached_file',true)).'"}'`),
  };
  const ids = Object.keys(ways).map((way, i) => add(picture(`way-${i}.jpg`, 400, 300, 0xff0000)));
  const nobody = ['memory', 'width'].map((n) => add(picture(`free-${n}.jpg`, 400, 300, 0xff0000)));
  php(`$page=function($c){return wp_insert_post(wp_slash(array('post_title'=>'Way','post_status'=>'publish','post_content'=>$c)));};
    ${Object.values(ways).map((code, i) => `$id=${ids[i]};$u=wp_get_attachment_url($id);${code}`).join('\n')}
    ${table('ewwwio_images', 'path VARCHAR(200)', `'ABSPATHwp-content/uploads/'.get_post_meta(${nobody[0]},'_wp_attached_file',true)`)}update_option('opm_header_image_width','${nobody[1]}');return 1;`);
  const unused = php(`${search}return array_map('intval',array_column(call_user_func($M.'found_files','unused',1,500),'media'));`);
  Object.keys(ways).forEach((way, i) => check(`in use: ${way}`, !unused.includes(ids[i])));
  check('the memory of an optimizer is not a use', unused.includes(nobody[0]));
  check('nor is a width', unused.includes(nobody[1]) || php(`return array_map('intval',array_column(call_user_func($M.'found_files','doubtful',1,500),'media'));`).includes(nobody[1]));

  // The database does not answer: the search must not end as if nothing were in use.
  const failed = php(`$wpdb->suppress_errors(true);$f=function($q) use($p){return preg_match('/^\\s*SELECT.*post_content/is',$q)?'SELECT nothing FROM {$p}nowhere':$q;};delete_option('openplug_media_scan');add_filter('query',$f);${search}remove_filter('query',$f);$wpdb->suppress_errors(false);return array(get_option('openplug_media_scan',null),(bool)call_user_func($M.'job'),(bool)get_transient('openplug_media_failed'));`);
  check('a search that can not read everything does not end', failed[0] === null && !failed[1] && failed[2], JSON.stringify(failed));
  php(`${search}return 1;`);

  // Stopped halfway: the file always comes back whole.
  const one = nobody[0], base = JSON.stringify(about(one).names), next = picture('next.jpg', 90, 70, 0x0000ff);
  const killed = (hook, code) => { try { wp('eval', `wp_set_current_user(1);\\OpenPlug\\Media\\load_admin();$n=0;add_filter('${hook}',function($v) use(&$n){if(2===++$n)posix_kill(getmypid(),9);return $v;},1);${code}`); return false; } catch { return true; } };
  for (const [what, code] of [['replaced', `\\OpenPlug\\Media\\replace_file(${one},'${next}','image/jpeg');`], ['set aside', `\\OpenPlug\\Media\\set_aside(${one});`]]) {
    const dead = killed('wp_delete_file', code);
    const back = php(`return $say(call_user_func($M.'put_back',${one}));`);
    check(`stopped while it is ${what}: it comes back whole`, dead && back === true && JSON.stringify(about(one).names) === base, JSON.stringify([dead, back, about(one).names]));
  }
  const rest = php(`$e=call_user_func($M.'keep_copy',${one},'away');$e['time']=time()-3*DAY_IN_SECONDS;call_user_func($M.'save_kept',${one},array($e));call_user_func($M.'tidy');return array(call_user_func($M.'kept',${one}),is_dir(wp_upload_dir()['basedir'].'/openplug-media-old/'.$e['folder']));`);
  check('what a stop leaves goes away, the file stays', rest[0].length === 0 && !rest[1] && JSON.stringify(about(one).names) === base, JSON.stringify(rest));
  const bin = php(`call_user_func($M.'set_aside',${one});wp_untrash_post(${one});return array(get_post(${one})->post_status,count(call_user_func($M.'kept',${one})));`);
  check('taken out of the bin of WordPress, its files come back', bin[0] === 'inherit' && bin[1] === 0 && JSON.stringify(about(one).names) === base, JSON.stringify(bin));

  // The lighter copies beside a file follow it; a file of the library with such a name does not.
  const light = php(`$f=get_attached_file(${one});$g=get_attached_file(${nobody[1]});foreach(array($f,$g) as $x)file_put_contents("$x.webp",'light');wp_insert_attachment(array('post_title'=>'Own','post_mime_type'=>'image/webp','post_status'=>'inherit'),"$g.webp");
    call_user_func($M.'set_aside',${one});$r=array(is_file("$f.webp"));call_user_func($M.'put_back',${one});$r[]=is_file("$f.webp");foreach(array(${one},${nobody[1]}) as $id)$r[]=$say(call_user_func($M.'replace_file',$id,'${next}','image/jpeg'));$r[]=is_file("$f.webp");$r[]=is_file("$g.webp");foreach(array(${one},${nobody[1]}) as $id)call_user_func($M.'put_back',$id);unlink("$g.webp");return $r;`);
  check('the lighter copies follow their file', JSON.stringify(light) === '[false,true,true,true,false,true]', JSON.stringify(light));

  // Folders of another plugin that has some for pages too.
  const boxes = php(`require_once WP_PLUGIN_DIR.'/openplug-media/includes/move.php';$wpdb->query("CREATE TABLE {$p}catfolders (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(90), parent INT, type VARCHAR(20))");$wpdb->query("CREATE TABLE {$p}catfolders_posts (folder_id INT, post_id INT)");foreach(array('Cats'=>'attachment','Cats of pages'=>'page') as $n=>$t)$wpdb->insert("{$p}catfolders",array('title'=>$n,'parent'=>0,'type'=>$t));$wpdb->insert("{$p}catfolders_posts",array('folder_id'=>1,'post_id'=>${one}));
    $r=call_user_func($M.'import_folders','catfolders');$n=wp_list_pluck(get_terms(array('taxonomy'=>'openplug_folder','hide_empty'=>false)),'name');$w=wp_get_object_terms(${one},'openplug_folder',array('fields'=>'names'));foreach(array('catfolders','catfolders_posts','ewwwio_images','opm_logos','opm_teams','opm_agents','opm_grids','opm_slider') as $t)$wpdb->query("DROP TABLE {$p}$t");delete_option('opm_header_image_width');return array($n,$w,$say($r));`);
  check('only the folders of files are copied', boxes[0].includes('Cats') && !boxes[0].includes('Cats of pages') && boxes[1].join() === 'Cats', JSON.stringify(boxes));
}
