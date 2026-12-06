<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Website\PageSeo;
use AdultCore\Website\PageSeoSchema;
use PDO;
use Throwable;

/** Public robots and sitemap output derived only from published CMS state. */
final class PublicDiscoveryController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path,string $method):void
    {
        if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');http_response_code(405);return;}
        header('Cache-Control: public, max-age=300');header('X-Content-Type-Options: nosniff');
        try{
            $license=(new LicenseManager($this->root))->config();$domain=is_array($license)?($license['domain']??null):null;
            if(!is_string($domain))throw new \RuntimeException('Licensed hostname unavailable.');
            $origin='https://'.\AdultCore\Licensing\CajunWebClient::domain($domain);
            if($path==='/robots.txt'){
                header('Content-Type: text/plain; charset=UTF-8');
                $body="User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /admin/\nDisallow: /members\nDisallow: /members/\nDisallow: /join\nDisallow: /media\nDisallow: /media/\nDisallow: /video\nDisallow: /video/\nDisallow: /downloads\nDisallow: /downloads/\nDisallow: /webhooks\nDisallow: /webhooks/\nDisallow: /install\nDisallow: /install/\nSitemap: ".$origin."/sitemap.xml\n";
            }else{
                header('Content-Type: application/xml; charset=UTF-8');$pdo=Connection::open($this->root);
                $pages=PageSeoSchema::installed($pdo)?(new PageSeo($pdo))->discoverablePages():self::publishedPages($pdo);
                $urls='';foreach($pages as $page){$slug=$page['slug'];$location=$origin.($slug==='home'?'/':'/p/'.$slug);
                    $urls.='<url><loc>'.htmlspecialchars($location,ENT_QUOTES|ENT_XML1,'UTF-8').'</loc></url>';}
                $body='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$urls.'</urlset>'."\n";
            }
            if($method==='GET')echo $body;
        }catch(Throwable){http_response_code(503);header('Cache-Control: no-store');}
    }

    /** @return list<array{slug:string,title:string}> */
    private static function publishedPages(PDO $pdo):array
    {
        $rows=$pdo->query("SELECT slug,title FROM ac_pages WHERE status='published' ORDER BY CASE WHEN slug='home' THEN 0 ELSE 1 END,slug,id LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
        $pages=[];foreach($rows as $row){$slug=(string)$row['slug'];if($slug==='home'||preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)===1)$pages[]=['slug'=>$slug,'title'=>(string)$row['title']];}
        return $pages;
    }
}
