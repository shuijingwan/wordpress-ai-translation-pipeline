<?php
/** Read-only native URL projection from the persisted P6 publish receipts. */
if(!defined('WP_CLI')||!WP_CLI)throw new RuntimeException('WP-CLI only');
add_filter('pre_http_request',static fn()=>new WP_Error('history_cdn_manifest_no_http'),PHP_INT_MAX);
$target=sanitize_key($args[0]??'');$offset=max(0,(int)($args[1]??0));
if ( 'auto' === ( $args[2] ?? '' ) ) {
    $key='swq_ml_auto_publications'; wp_cache_delete($key,'options'); wp_cache_delete('notoptions','options');
    $published=(array)get_option($key,[]); $records=[];
    foreach(array_slice(array_values($published),$offset,2) as $receipt) {
        $id=(int)$receipt['source_id']; $kind=$receipt['kind']; $urls=[];
        $group=SWQ_Multilingual_Relations::group($kind,$id);
        if (is_wp_error($group)) throw new RuntimeException('Automatic publication relation changed before CDN projection');
        foreach($group as $lang=>$member) {
            $home=pll_home_url($lang); $host=wp_parse_url($home,PHP_URL_HOST);
            $add=static function($url)use(&$urls,$host){if(!is_string($url)||wp_parse_url($url,PHP_URL_HOST)!==$host)throw new RuntimeException('Unexpected automatic public URL');$urls[]=$url;};
            if('term'===$kind){$add(get_term_link($member));continue;}
            if(get_post_status($member)!=='publish')continue;
            $add(get_permalink($member));$add($home);
            foreach(['category','post_tag','series'] as $tax) {
                if(!taxonomy_exists($tax))continue;
                $terms=wp_get_object_terms($member,$tax,['fields'=>'ids','lang'=>'']);if(is_wp_error($terms))throw new RuntimeException('Could not project published article archives');
                foreach($terms as $term)$add(get_term_link($term));
            }
        }
        $records[]=['source_id'=>$id,'urls'=>array_values(array_unique($urls))];
    }
    echo wp_json_encode(['plan'=>hash('sha256','swq-p7-auto-publications'),'status'=>'running','offset'=>$offset,'published'=>count($published),'records'=>$records],JSON_UNESCAPED_SLASHES),"\n";return;
}
$key='swq_ml_history_run_'.$target;wp_cache_delete($key,'options');wp_cache_delete('notoptions','options');$run=get_option($key,[]);if(!$run)throw new RuntimeException('Missing persisted history scope');
$records=[];foreach(array_slice(array_values($run['published']),$offset,15)as $receipt){$group=SWQ_Multilingual_Relations::group('post',(int)$receipt['source_id']);if(is_wp_error($group)||($group[$target]??0)!==(int)$receipt['target_id'])throw new RuntimeException('Published relation changed; inspect before purging');$urls=[];foreach($group as $lang=>$id){if(get_post_status($id)!=='publish')continue;$url=get_permalink($id);if(!is_string($url)||wp_parse_url($url,PHP_URL_HOST)!==wp_parse_url(pll_home_url($lang),PHP_URL_HOST))throw new RuntimeException('Invalid public member URL');$urls[]=$url;}$records[]=['source_id'=>(int)$receipt['source_id'],'target_id'=>(int)$receipt['target_id'],'urls'=>array_values(array_unique($urls))];}
echo wp_json_encode(['plan'=>$run['plan'],'status'=>$run['status'],'offset'=>$offset,'published'=>count($run['published']),'records'=>$records],JSON_UNESCAPED_SLASHES),"\n";
