<?php
class CastoramaProductScraper {
    private $base_url = "https://www.castorama.pl";
    private $search_url = "https://www.castorama.pl/search?q=";
    private $api_search_url = "https://www.castorama.pl/api/rest/headless/public/search/products?currentPage=1&pageSize=24&query=";
    private $files_directory = 'generated_files';
    private $sitemap_directory = 'sitemaps';
    private $max_files = 20;
    
    // Lista cech do wykluczenia dla Castoramy
    private $excluded_features = [
        'Kraj pochodienia',
        'Kod dostawcy',
        'Referencja dostawcy',
        'Gwarancja',
        'Instrukcja montażu',
        'Certyfikat',
        'Grupa asortymentowa',
        'Kategoria',
        'Marka'
    ];
    
    public function __construct() {
        if (!is_dir($this->files_directory)) {
            mkdir($this->files_directory, 0755, true);
        }
        if (!is_dir($this->sitemap_directory)) {
            mkdir($this->sitemap_directory, 0755, true);
        }
        
        $this->cleanupOldFiles();
        $this->updateSitemaps();
    }
    
    private function updateSitemaps() {
        $sitemap_urls = [
            'https://www.castorama.pl/static/sitemap.xml',
            'https://www.castorama.pl/static/sitemap1.xml'
        ];
        
        foreach ($sitemap_urls as $sitemap_url) {
            $this->downloadSitemapIfNewer($sitemap_url);
        }
    }
    
    private function downloadSitemapIfNewer($sitemap_url) {
        try {
            $filename = basename(parse_url($sitemap_url, PHP_URL_PATH));
            $local_path = $this->sitemap_directory . '/' . $filename;
            
            if (file_exists($local_path)) {
                $local_time = filemtime($local_path);
                $remote_time = $this->getRemoteFileTime($sitemap_url);
                
                if ($remote_time <= $local_time) {
                    return;
                }
            }
            
            $content = $this->makeRequest($sitemap_url);
            if ($content) {
                file_put_contents($local_path, $content);
                error_log("Zaktualizowano sitemapę: " . $filename);
                $this->createEanMap($content, $filename);
            }
            
        } catch (Exception $e) {
            error_log("Błąd aktualizacji sitemap: " . $e->getMessage());
        }
    }
    
    private function getRemoteFileTime($url) {
        try {
            $headers = get_headers($url, 1);
            if (isset($headers['Last-Modified'])) {
                return strtotime($headers['Last-Modified']);
            }
        } catch (Exception $e) {
            error_log("Błąd pobierania czasu modyfikacji: " . $e->getMessage());
        }
        return 0;
    }
    
    private function createEanMap($xml_content, $source_filename) {
        try {
            $xml = simplexml_load_string($xml_content);
            if ($xml === false) return;
            
            $ean_map = [];
            
            foreach ($xml->url as $url) {
                $loc = (string)$url->loc;
                $ean = $this->extractEANFromUrl($loc);
                if ($ean) {
                    $ean_map[$ean] = $loc;
                }
            }
            
            if (!empty($ean_map)) {
                $map_filename = str_replace('.xml', '_map.json', $source_filename);
                $map_filepath = $this->sitemap_directory . '/' . $map_filename;
                file_put_contents($map_filepath, json_encode($ean_map, JSON_PRETTY_PRINT));
                error_log("Utworzono mapę EAN: " . $map_filename . " (" . count($ean_map) . " produktów)");
            }
            
        } catch (Exception $e) {
            error_log("Błąd tworzenia mapy EAN: " . $e->getMessage());
        }
    }
    
    private function extractEANFromUrl($url) {
        $patterns = [
            '/(\d+)_CAPL\.prd/',
            '/(\d+)\.html/',
            '/\/(\d{13,14})(?:_CAPL\.prd|\.html|$)/'
        ];
        
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $match)) {
                return $match[1];
            }
        }
        return null;
    }
    
    public function findProductByEAN($ean) {
        try {
            $normalized_url = $this->normalizeInputUrl($ean);
            if ($normalized_url) {
                return $normalized_url;
            }
            
            $product_url = $this->searchInLocalSitemaps($ean);
            if ($product_url) {
                return $product_url;
            }
            
            $product_url = $this->searchViaAPI($ean);
            if ($product_url) {
                return $product_url;
            }
            
            $product_url = $this->searchViaHTML($ean);
            if ($product_url) {
                return $product_url;
            }
            
            $direct_url = $this->generateDirectUrl($ean);
            if ($direct_url && $this->checkProductExists($direct_url)) {
                return $direct_url;
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("Błąd przy wyszukiwaniu EAN: " . $e->getMessage());
            return null;
        }
    }
    
    private function normalizeInputUrl($input) {
        $input = trim($input);
        
        if (preg_match('/^https?:\/\/www\.castorama\.pl\/.+/i', $input)) {
            return $input;
        }
        
        if (preg_match('/^www\.castorama\.pl\/.+/i', $input)) {
            return 'https://' . $input;
        }
        
        if (preg_match('/^castorama\.pl\/.+/i', $input)) {
            return 'https://www.' . $input;
        }
        
        if (preg_match('/^\/product\/.+/i', $input)) {
            return $this->base_url . $input;
        }
        
        return null;
    }
    
    private function searchInLocalSitemaps($ean) {
        try {
            $json_maps = glob($this->sitemap_directory . '/*_map.json');
            if ($json_maps) {
                foreach ($json_maps as $json_map) {
                    $content = file_get_contents($json_map);
                    if ($content) {
                        $ean_map = json_decode($content, true);
                        if (is_array($ean_map) && isset($ean_map[$ean])) {
                            return $ean_map[$ean];
                        }
                    }
                }
            }
            
            $sitemap_files = glob($this->sitemap_directory . '/*.xml');
            if ($sitemap_files) {
                foreach ($sitemap_files as $sitemap_file) {
                    $product_url = $this->searchInSitemapFile($sitemap_file, $ean);
                    if ($product_url) {
                        return $product_url;
                    }
                }
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("Błąd przy wyszukiwaniu w sitemapach: " . $e->getMessage());
            return null;
        }
    }
    
    private function searchInSitemapFile($sitemap_file, $ean) {
        try {
            $content = file_get_contents($sitemap_file);
            if (!$content) return null;
            
            $patterns = [
                "/https:\/\/www\.castorama\.pl\/product\/[^\"]*" . preg_quote($ean, '/') . "[^\"]*\.prd/",
                "/https:\/\/www\.castorama\.pl\/product\/[^\"]*" . preg_quote($ean, '/') . "[^\"]*\.html/"
            ];
            
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $content, $matches)) {
                    return $matches[0];
                }
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("Błąd przeszukiwania sitemap: " . $e->getMessage());
            return null;
        }
    }
    
    public function getSitemapStats() {
        $stats = [
            'total_eans' => 0,
            'sitemap_files' => [],
            'last_update' => null,
        ];
        
        try {
            $sitemap_files = glob($this->sitemap_directory . '/*.xml');
            $json_maps = glob($this->sitemap_directory . '/*_map.json');
            
            if ($sitemap_files) {
                foreach ($sitemap_files as $file) {
                    $file_info = [
                        'filename' => basename($file),
                        'size' => $this->formatFileSize(filesize($file)),
                        'modified' => date('Y-m-d H:i:s', filemtime($file))
                    ];
                    $stats['sitemap_files'][] = $file_info;
                }
            }
            
            if ($json_maps) {
                foreach ($json_maps as $map_file) {
                    $content = file_get_contents($map_file);
                    if ($content) {
                        $ean_map = json_decode($content, true);
                        if (is_array($ean_map)) {
                            $stats['total_eans'] += count($ean_map);
                        }
                    }
                }
            }
            
            $stats['last_update'] = date('Y-m-d H:i:s');
            
        } catch (Exception $e) {
            error_log("Błąd przy pobieraniu statystyk sitemap: " . $e->getMessage());
        }
        
        return $stats;
    }
    
    public function refreshSitemaps() {
        try {
            $sitemap_urls = [
                'https://www.castorama.pl/static/sitemap.xml',
                'https://www.castorama.pl/static/sitemap1.xml'
            ];
            
            foreach ($sitemap_urls as $sitemap_url) {
                $this->forceDownloadSitemap($sitemap_url);
            }
            
            return true;
            
        } catch (Exception $e) {
            error_log("Błąd przy odświeżaniu sitemap: " . $e->getMessage());
            return false;
        }
    }
    
    private function forceDownloadSitemap($sitemap_url) {
        try {
            $filename = basename(parse_url($sitemap_url, PHP_URL_PATH));
            $local_path = $this->sitemap_directory . '/' . $filename;
            
            $content = $this->makeRequest($sitemap_url);
            if ($content) {
                file_put_contents($local_path, $content);
                $this->createEanMap($content, $filename);
                return true;
            }
            
            return false;
            
        } catch (Exception $e) {
            error_log("Błąd wymuszonego pobierania sitemap: " . $e->getMessage());
            return false;
        }
    }

    // POZOSTAŁE METODY
    private function searchViaAPI($ean) {
        try {
            $api_url = $this->api_search_url . urlencode($ean);
            $json_data = $this->makeRequest($api_url);
            
            if (!$json_data) return null;
            
            $data = json_decode($json_data, true);
            
            if (isset($data['products']) && is_array($data['products'])) {
                foreach ($data['products'] as $product) {
                    if (isset($product['sku']) && $product['sku'] == $ean) {
                        return $this->base_url . $product['url'];
                    }
                    if (isset($product['id']) && strpos($product['id'], $ean) !== false) {
                        return $this->base_url . $product['url'];
                    }
                    if (isset($product['url']) && strpos($product['url'], $ean) !== false) {
                        return $this->base_url . $product['url'];
                    }
                }
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("Błąd API: " . $e->getMessage());
            return null;
        }
    }
    
    private function searchViaHTML($ean) {
        try {
            $search_url = $this->search_url . urlencode($ean);
            $html = $this->makeRequest($search_url);
            
            if (!$html) return null;

            $product_url = $this->extractFromEmbeddedJson($html, $ean);
            if ($product_url) return $product_url;

            return null;
            
        } catch (Exception $e) {
            error_log("Błąd HTML search: " . $e->getMessage());
            return null;
        }
    }
    
    private function extractFromEmbeddedJson($html, $ean) {
        $patterns = [
            '/"products":\s*(\[.*?\])\s*,\s*"facets"/is',
            '/"productData":\s*(\[.*?\])/is',
        ];
        
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                $json_data = $match[1];
                $data = json_decode($json_data, true);
                
                if (is_array($data)) {
                    foreach ($data as $product) {
                        if (isset($product['sku']) && $product['sku'] == $ean) {
                            return $this->base_url . $product['url'];
                        }
                    }
                }
            }
        }
        
        return null;
    }
    
    private function generateDirectUrl($ean) {
        return $this->base_url . "/product/{$ean}_CAPL.prd";
    }
    
    private function checkProductExists($url) {
        try {
            $html = $this->makeRequest($url);
            if (!$html) return false;
            
            if (strpos($html, 'error-404') !== false || 
                strpos($html, 'Nie znaleziono produktu') !== false) {
                return false;
            }
            
            if (preg_match('/<h1[^>]*class="[^"]*product-name[^"]*"[^>]*>/i', $html)) {
                return true;
            }
            
            return false;
            
        } catch (Exception $e) {
            return false;
        }
    }
    
    public function getProductData($product_url, $ean) {
        try {
            $html = $this->makeRequest($product_url);
            if (!$html) {
                return ["error" => "Nie udało się pobrać strony produktu"];
            }
            
            return $this->parseProductPage($html, $product_url, $ean);
            
        } catch (Exception $e) {
            return ["error" => "Błąd przy pobieraniu danych: " . $e->getMessage()];
        }
    }
    
    private function parseProductPage($html, $product_url, $ean) {
        // Najpierw próbujemy wyciągnąć EAN z sekcji specifications
        $specifications_ean = $this->extractEANFromSpecifications($html);
        
        $data = [
            'title' => ['Produkt Castorama'],
            'main_sku' => [$specifications_ean ?: $ean],
            'product_picture' => null,
            'product_brand' => null,
            'attributes_list_object' => $this->extractTechnicalSpecifications($html),
            'pictograms' => $this->extractPictograms($html),
            'print_date' => date('d.m.Y'),
            'print_hour' => date('H:i')
        ];
        
        // Extract product title
        $title_patterns = [
            '/<h1[^>]*class="[^"]*product-name[^"]*"[^>]*>(.*?)<\/h1>/i',
            '/<title[^>]*>(.*?)<\/title>/i',
        ];
        
        foreach ($title_patterns as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                $title = strip_tags(trim($match[1]));
                $title = preg_replace('/\s*-\s*Castorama\s*$/', '', $title);
                $data['title'][0] = $title;
                break;
            }
        }
        
        // Extract product image
        if (preg_match('/<meta[^>]*property="og:image"[^>]*content="([^"]*)"[^>]*>/i', $html, $match)) {
            $data['product_picture'] = $this->normalizeUrl($match[1]);
        }
        
        // Extract brand
        $data['product_brand'] = $this->extractBrand($html);
        
        return $data;
    }
    
    /**
     * Extract EAN from specifications section
     */
    private function extractEANFromSpecifications($html) {
        // Szukamy "Kod produktu" w tabeli specifications
        if (preg_match('/<th[^>]*>.*?Kod produktu.*?<\/th>\s*<td[^>]*>(.*?)<\/td>/is', $html, $match)) {
            $code = trim(strip_tags($match[1]));
            if (preg_match('/\d{13,14}/', $code, $ean_match)) {
                return $ean_match[0];
            }
        }
        
        // Alternatywnie szukamy po "Kod" i "EAN"
        $patterns = [
            '/<th[^>]*>.*?Kod.*?<\/th>\s*<td[^>]*>(\d+)<\/td>/is',
            '/<th[^>]*>.*?EAN.*?<\/th>\s*<td[^>]*>(\d+)<\/td>/is',
            '/<td[^>]*>.*?Kod produktu.*?<\/td>\s*<td[^>]*>(\d+)<\/td>/is'
        ];
        
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                return trim(strip_tags($match[1]));
            }
        }
        
        return null;
    }
    
    /**
     * Extract technical specifications - POPRAWIONA WERSJA
     */
    private function extractTechnicalSpecifications($html) {
        $specs = [];
        
        // Szukamy tabeli specyfikacji technicznej - POPRAWIONE
        // Szukamy h3 z id="specifications" a potem tabelę po nim
        if (preg_match('/<h3[^>]*id="specifications"[^>]*>.*?<\/h3>\s*<table[^>]*>(.*?)<\/table>/is', $html, $table_match)) {
            $table_html = $table_match[1];
            
            // Parsujemy wiersze tabeli
            if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $table_html, $row_matches)) {
                foreach ($row_matches[1] as $row) {
                    $spec = $this->parseSpecificationRow($row);
                    if ($spec && !$this->shouldExcludeFeature($spec['label'])) {
                        $specs[] = $spec;
                    }
                }
            }
        }
        
        // Alternatywnie: szukamy tabeli z aria-labelledby="specifications"
        if (empty($specs) && preg_match('/<table[^>]*aria-labelledby="specifications"[^>]*>(.*?)<\/table>/is', $html, $table_match)) {
            $table_html = $table_match[1];
            
            if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $table_html, $row_matches)) {
                foreach ($row_matches[1] as $row) {
                    $spec = $this->parseSpecificationRow($row);
                    if ($spec && !$this->shouldExcludeFeature($spec['label'])) {
                        $specs[] = $spec;
                    }
                }
            }
        }
        
        return $specs;
    }
    
    /**
     * Parsuje wiersz specyfikacji
     */
    private function parseSpecificationRow($row) {
        if (preg_match_all('/<(td|th)[^>]*>(.*?)<\/(td|th)>/is', $row, $cell_matches)) {
            $cells = $cell_matches[2];
            
            if (count($cells) >= 2) {
                $label = trim(strip_tags($cells[0]));
                $value = trim(strip_tags($cells[1]));
                
                // Czyszczenie wartości
                $label = preg_replace('/\s+/', ' ', $label);
                $value = preg_replace('/\s+/', ' ', $value);
                
                // Usuwamy znaki specjalne
                $label = trim($label, " \t\n\r\0\x0B:");
                $value = trim($value, " \t\n\r\0\x0B");
                
                if (!empty($label) && !empty($value) && $label !== $value) {
                    return [
                        'label' => htmlspecialchars($label),
                        'value' => htmlspecialchars($value)
                    ];
                }
            }
        }
        return null;
    }
    
    /**
     * Extract brand
     */
    private function extractBrand($html) {
        $brand_patterns = [
            '/<meta[^>]*itemprop="brand"[^>]*content="([^"]*)"[^>]*>/i',
            '/<span[^>]*class="[^"]*brand[^"]*"[^>]*>(.*?)<\/span>/i',
            '/<div[^>]*class="[^"]*product-brand[^"]*"[^>]*>(.*?)<\/div>/i',
            // Szukamy w specyfikacji "Marka"
            '/<th[^>]*>.*?Marka.*?<\/th>\s*<td[^>]*>(.*?)<\/td>/is'
        ];
        
        foreach ($brand_patterns as $pattern) {
            if (preg_match($pattern, $html, $match)) {
                $brand = trim(strip_tags($match[1]));
                return !empty($brand) ? $brand : null;
            }
        }
        return null;
    }
    
    /**
     * Extract pictograms
     */
    private function extractPictograms($html) {
        $pictograms = [];
        
        $pictogram_patterns = [
            '/<img[^>]*src="([^"]*pictogram[^"]*\.(jpg|jpeg|png|gif|svg))"[^>]*>/i',
            '/<img[^>]*class="[^"]*pictogram[^"]*"[^>]*src="([^"]*)"[^>]*>/i',
        ];
        
        foreach ($pictogram_patterns as $pattern) {
            if (preg_match_all($pattern, $html, $matches)) {
                foreach ($matches[1] as $img_url) {
                    $normalized = $this->normalizeUrl($img_url);
                    if ($normalized) {
                        $pictograms[] = $normalized;
                    }
                }
            }
        }
        
        return array_unique($pictograms);
    }
    
    /**
     * Sprawdza czy cecha powinna być wykluczona
     */
    private function shouldExcludeFeature($label) {
        $label = trim($label);
        foreach ($this->excluded_features as $excluded) {
            if (stripos($label, $excluded) !== false) {
                return true;
            }
        }
        return false;
    }
    
    private function makeRequest($url) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\r\n" .
                           "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,image/apng,*/*;q=0.8\r\n" .
                           "Accept-Language: pl-PL,pl;q=0.9,en-US;q=0.8,en;q=0.7\r\n",
                'timeout' => 15,
                'ignore_errors' => true
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false
            ]
        ]);
        
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            $error = error_get_last();
            error_log("HTTP request failed for URL: " . $url . " - " . ($error['message'] ?? 'Unknown error'));
            return false;
        }
        return $response;
    }
    
    private function normalizeUrl($url) {
        if (!$url) return null;
        if (strpos($url, 'http') === 0) return $url;
        if (strpos($url, '//') === 0) return 'https:' . $url;
        return $this->base_url . $url;
    }
    
    private function cleanupOldFiles() {
        try {
            $files = glob($this->files_directory . '/*.html');
            if (!$files) return;
            
            if (count($files) > $this->max_files) {
                usort($files, function($a, $b) {
                    return filemtime($a) - filemtime($b);
                });
                
                $files_to_delete = count($files) - $this->max_files;
                for ($i = 0; $i < $files_to_delete; $i++) {
                    if (file_exists($files[$i])) {
                        unlink($files[$i]);
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Błąd przy czyszczeniu plików: " . $e->getMessage());
        }
    }
    
    public function getRecentFiles($limit = 10) {
        try {
            $files = glob($this->files_directory . '/*.html');
            if (!$files) return [];
            
            usort($files, function($a, $b) {
                return filemtime($b) - filemtime($a);
            });
            
            $recent_files = [];
            foreach (array_slice($files, 0, $limit) as $file) {
                if (file_exists($file)) {
                    $filename = basename($file);
                    $filetime = filemtime($file);
                    $filesize = filesize($file);
                    
                    $recent_files[] = [
                        'filename' => $filename,
                        'path' => $file,
                        'size' => $this->formatFileSize($filesize),
                        'date' => date('d.m.Y H:i', $filetime),
                        'url' => $this->files_directory . '/' . $filename
                    ];
                }
            }
            
            return $recent_files;
        } catch (Exception $e) {
            error_log("Błąd przy pobieraniu listy plików: " . $e->getMessage());
            return [];
        }
    }
    
    private function formatFileSize($bytes) {
        if ($bytes == 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }
    
    public function generateFilename($ean_numbers) {
        $eans = array_slice($ean_numbers, 0, 3);
        $filename_eans = implode('_', $eans);
        
        if (count($ean_numbers) > 3) {
            $filename_eans .= '_and_' . (count($ean_numbers) - 3) . '_more';
        }
        
        $filename_eans = preg_replace('/[^a-zA-Z0-9_-]/', '_', $filename_eans);
        $filename_eans = substr($filename_eans, 0, 100);
        
        $timestamp = date('Y-m-d_H-i-s');
        return "castorama_{$filename_eans}_{$timestamp}.html";
    }
    
    private function generateBarcode($code) {
        return "https://barcode.tec-it.com/barcode.ashx?data=" . urlencode($code) . "&code=Code128&dpi=120&format=png&unit=px&height=35&width=200&hidehrt=TRUE";
    }
    
    public function generateMultiProductHtmlTemplate($products_data) {
        ob_start();
        ?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Karty Techniczne Produktów - Castorama</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; background: #fff; }
        
        .product-card { 
            page-break-inside: avoid; 
            margin-bottom: 20px; 
            border: 1px solid #ddd; 
            padding: 20px;
            background: #fff;
        }
        
        .product-header { 
            display: flex; 
            justify-content: space-between; 
            align-items: flex-start; 
            margin-bottom: 20px; 
            border-bottom: 2px solid #0078d7; 
            padding-bottom: 15px;
        }
        
        .product-title { 
            font-size: 24px; 
            font-weight: bold; 
            color: #0078d7; 
            flex: 1;
        }
        
        .product-image { 
            max-width: 200px; 
            max-height: 200px; 
            margin-left: 20px; 
        }
        
        .product-image img { 
            max-width: 100%; 
            max-height: 100%; 
            object-fit: contain; 
        }
        
        .barcode { 
            text-align: center; 
            margin: 10px 0; 
        }
        
        .barcode img { 
            max-width: 200px; 
            height: auto; 
        }
        
        .specifications { 
            width: 100%; 
            border-collapse: collapse; 
            margin: 15px 0; 
        }
        
        .specifications th, 
        .specifications td { 
            border: 1px solid #ddd; 
            padding: 8px 12px; 
            text-align: left; 
        }
        
        .specifications th { 
            background: #f5f5f5; 
            font-weight: bold; 
            width: 40%; 
        }
        
        .specifications tr:nth-child(even) { 
            background: #f9f9f9; 
        }
        
        .pictograms { 
            margin: 15px 0; 
            padding: 10px; 
            border: 1px solid #ddd; 
            background: #f9f9f9; 
        }
        
        .pictograms h3 { 
            margin-bottom: 10px; 
            color: #0078d7; 
        }
        
        .pictogram-grid { 
            display: flex; 
            flex-wrap: wrap; 
            gap: 10px; 
        }
        
        .pictogram-item { 
            text-align: center; 
            max-width: 100px; 
        }
        
        .pictogram-item img { 
            max-width: 50px; 
            max-height: 50px; 
        }
        
        .footer { 
            margin-top: 20px; 
            padding-top: 10px; 
            border-top: 1px solid #ddd; 
            font-size: 12px; 
            color: #666; 
            text-align: right; 
        }
        
        .brand-section { 
            margin: 10px 0; 
            padding: 10px; 
            background: #f0f8ff; 
            border-left: 3px solid #0078d7; 
        }
        
        @media print {
            .product-card { 
                page-break-inside: avoid; 
                border: 1px solid #000; 
            }
            body { 
                background: #fff; 
            }
        }
    </style>
</head>
<body>
    <?php foreach ($products_data as $index => $product): ?>
    <div class="product-card">
        <div class="product-header">
            <div class="product-info">
                <h1 class="product-title"><?= htmlspecialchars($product['title'][0] ?? 'Produkt Castorama') ?></h1>
                
                <?php if (!empty($product['product_brand'])): ?>
                <div class="brand-section">
                    <strong>Marka:</strong> <?= htmlspecialchars($product['product_brand']) ?>
                </div>
                <?php endif; ?>
                
                <div class="barcode">
                    <?php if (!empty($product['main_sku'][0])): ?>
                    <img src="<?= $this->generateBarcode($product['main_sku'][0]) ?>" alt="Kod kreskowy">
                    <div>EAN: <?= htmlspecialchars($product['main_sku'][0]) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if (!empty($product['product_picture'])): ?>
            <div class="product-image">
                <img src="<?= htmlspecialchars($product['product_picture']) ?>" alt="Zdjęcie produktu">
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($product['attributes_list_object'])): ?>
        <table class="specifications">
            <thead>
                <tr>
                    <th>Parametr</th>
                    <th>Wartość</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($product['attributes_list_object'] as $spec): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($spec['label']) ?></strong></td>
                    <td><?= htmlspecialchars($spec['value']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <?php if (!empty($product['pictograms'])): ?>
        <div class="pictograms">
            <h3>Piktogramy i symbole</h3>
            <div class="pictogram-grid">
                <?php foreach ($product['pictograms'] as $pictogram): ?>
                <div class="pictogram-item">
                    <img src="<?= htmlspecialchars($pictogram) ?>" alt="Piktogram">
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="footer">
            Wygenerowano: <?= htmlspecialchars($product['print_date'] ?? '') ?> o <?= htmlspecialchars($product['print_hour'] ?? '') ?> | Castorama
        </div>
    </div>
    
    <?php if ($index < count($products_data) - 1): ?>
    <div style="page-break-after: always;"></div>
    <?php endif; ?>
    
    <?php endforeach; ?>
</body>
</html>
        <?php
        return ob_get_clean();
    }
    
    public function getExcludedFeatures() {
        return $this->excluded_features;
    }
    
    public function getFilesDirectory() {
        return $this->files_directory;
    }
}

// MAIN PROCESSING
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ean_numbers_input = trim($_POST['ean_numbers'] ?? '');
    $refresh_sitemap = isset($_POST['refresh_sitemap']);
    
    if (!empty($ean_numbers_input) || $refresh_sitemap) {
        try {
            $scraper = new CastoramaProductScraper();
            
            if ($refresh_sitemap) {
                $success = $scraper->refreshSitemaps();
                $result = $success ? 
                    ['success' => true, 'message' => 'Sitemapy zostały odświeżone pomyślnie'] :
                    ['error' => 'Nie udało się odświeżyć sitemap'];
            }
            
            if (!empty($ean_numbers_input)) {
                $ean_numbers = preg_split('/[\s,\n]+/', $ean_numbers_input, -1, PREG_SPLIT_NO_EMPTY);
                $ean_numbers = array_map('trim', $ean_numbers);
                $ean_numbers = array_unique($ean_numbers);
                
                if (count($ean_numbers) > 0) {
                    $products_data = [];
                    $found_products = [];
                    $not_found_products = [];
                    $found_eans = []; 
                    
                    foreach ($ean_numbers as $ean_number) {
                        $product_url = $scraper->findProductByEAN($ean_number);

                        if ($product_url) {
                            $product_data = $scraper->getProductData($product_url, $ean_number);
                            
                            if (!isset($product_data['error'])) {
                                $products_data[] = $product_data;
                                $found_products[] = [
                                    'ean' => $product_data['main_sku'][0],
                                    'url' => $product_url,
                                    'title' => $product_data['title'][0]
                                ];
                                $found_eans[] = $product_data['main_sku'][0];
                            } else {
                                $not_found_products[] = [
                                    'ean' => $ean_number,
                                    'error' => $product_data['error']
                                ];
                            }
                        } else {
                            $not_found_products[] = [
                                'ean' => $ean_number,
                                'error' => 'Nie znaleziono produktu'
                            ];
                        }

                        usleep(500000);
                    }
                    
                    if (!empty($products_data)) {
                        $html_output = $scraper->generateMultiProductHtmlTemplate($products_data);
                        
                        $filename = $scraper->generateFilename($found_eans);
                        $filepath = $scraper->getFilesDirectory() . '/' . $filename;
                        
                        if (file_put_contents($filepath, $html_output)) {
                            $recent_files = $scraper->getRecentFiles(10);
                            $sitemap_stats = $scraper->getSitemapStats();
                            
                            $result = [
                                'success' => true,
                                'filename' => $filename,
                                'fileurl' => $scraper->getFilesDirectory() . '/' . $filename,
                                'found_count' => count($found_products),
                                'not_found_count' => count($not_found_products),
                                'found_products' => $found_products,
                                'not_found_products' => $not_found_products,
                                'recent_files' => $recent_files,
                                'sitemap_stats' => $sitemap_stats
                            ];
                        } else {
                            $result = ['error' => 'Nie udało się zapisać pliku.'];
                        }
                    } else {
                        $result = ['error' => 'Nie znaleziono żadnych produktów'];
                    }
                } else {
                    $result = ['error' => 'Nie podano żadnych kodów EAN'];
                }
            }
            
        } catch (Exception $e) {
            $result = ['error' => "Błąd: " . $e->getMessage()];
        }
    } else {
        $result = ['error' => 'Proszę podać kody EAN'];
    }
}

try {
    $scraper = new CastoramaProductScraper();
    $recent_files = $scraper->getRecentFiles(10);
    $sitemap_stats = $scraper->getSitemapStats();
} catch (Exception $e) {
    $recent_files = [];
    $sitemap_stats = [];
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>MoKaTe - Karty Techniczne Castorama</title>
    <style>
        body { 
            font-family: Arial, sans-serif; 
            background: #fff; 
            margin: 20px;
            color: #333;
        }
        
        .container { 
            max-width: 1200px; 
            margin: 0 auto; 
            display: flex;
            gap: 20px;
        }
        
        .main-content {
            flex: 1;
        }
        
        .sidebar {
            width: 300px;
            background: #f9f9f9;
            padding: 15px;
            border-radius: 5px;
        }
        
        .header { 
            background: #0078d7; 
            color: white; 
            padding: 15px; 
            text-align: center;
            margin-bottom: 20px;
        }
        
        .instructions { 
            background: #f9f9f9; 
            padding: 15px; 
            margin-bottom: 20px; 
            border-left: 3px solid #0078d7;
        }
        
        .search-form { 
            margin-bottom: 20px; 
        }
        
        textarea { 
            width: 97%; 
            height: 120px; 
            padding: 10px; 
            border: 1px solid #ccc; 
            margin-bottom: 10px;
        }
        
        .btn-primary {
            padding: 10px 20px; 
            background: #0078d7; 
            color: white; 
            border: none; 
            cursor: pointer; 
        }
        
        .btn-primary:hover { 
            background: #106ebe; 
        }
        
        .alert {
            padding: 10px;
            margin: 10px 0;
            border-left: 3px solid;
        }
        
        .alert-error { 
            background: #ffeaea; 
            border-left-color: #c0392b;
        }
        
        .alert-success { 
            background: #f0fff0; 
            border-left-color: #27ae60;
        }
        
        .download-section { 
            text-align: center;  
            padding: 15px; 
            background: #f0f8f0; 
            margin: 15px 0;
        }
        
        .download-link { 
            display: inline-block;
            padding: 10px 15px; 
            background: #27ae60; 
            color: white; 
            text-decoration: none; 
        }
        
        .products-list { 
            margin: 10px 0; 
        }
        
        .product-item { 
            padding: 8px 0; 
            border-bottom: 1px solid #eee; 
        }
        
        .sitemap-stats {
            background: #f0f8ff;
            padding: 15px;
            margin: 15px 0;
            border-radius: 5px;
            border-left: 4px solid #0078d7;
        }
        
        .sitemap-info {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 10px;
            margin-top: 10px;
        }
        
        .stat-item {
            background: white;
            padding: 8px;
            border-radius: 3px;
            border: 1px solid #ddd;
        }
        
        .stat-label {
            font-size: 12px;
            color: #666;
        }
        
        .stat-value {
            font-weight: bold;
            color: #0078d7;
        }
        
        .refresh-btn {
            background: #28a745;
            color: white;
            border: none;
            padding: 8px 15px;
            border-radius: 3px;
            cursor: pointer;
            margin-left: 10px;
        }
        
        .refresh-btn:hover {
            background: #218838;
        }
        
        .recent-files {
            margin-top: 20px;
        }
        
        .recent-file-item {
            padding: 8px;
            margin-bottom: 8px;
            background: white;
            border: 1px solid #ddd;
            border-radius: 3px;
        }
        
        .recent-file-name {
            font-weight: bold;
            word-break: break-all;
        }
        
        .recent-file-info {
            font-size: 11px;
            color: #666;
            margin-top: 3px;
        }
        
        .recent-file-link {
            display: inline-block;
            margin-top: 5px;
            font-size: 11px;
            color: #0078d7;
            text-decoration: none;
        }
        
        .sidebar-title {
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 10px;
            color: #0078d7;
            border-bottom: 2px solid #0078d7;
            padding-bottom: 5px;
        }
        
        .no-files {
            color: #999;
            font-style: italic;
            text-align: center;
            padding: 20px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="main-content">
            <div class="header">
                <h1>MoKaTe - Karty Techniczne Castorama</h1>
                <div>Z zaawansowanym systemem sitemap</div>
            </div>
            
            <div class="sitemap-stats">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <strong>📊 Statystyki Sitemap</strong>
                    <form method="POST" style="display: inline;">
                        <input type="hidden" name="refresh_sitemap" value="1">
                        <button type="submit" class="refresh-btn">
                            🔄 Odśwież Sitemapy
                        </button>
                    </form>
                </div>
                
                <div class="sitemap-info">
                    <div class="stat-item">
                        <div class="stat-label">Znalezione EANy</div>
                        <div class="stat-value"><?= $sitemap_stats['total_eans'] ?? 0 ?></div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Pliki sitemap</div>
                        <div class="stat-value"><?= count($sitemap_stats['sitemap_files'] ?? []) ?></div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Ostatnia aktualizacja</div>
                        <div class="stat-value"><?= $sitemap_stats['last_update'] ?? 'Nigdy' ?></div>
                    </div>
                </div>
            </div>
            
            <div class="instructions">
                <strong>Instrukcja:</strong> Wpisz kody EAN produktów lub linki do produktów Castorama w dowolnym formacie:<br>
                <em>System pobiera dane techniczne bezpośrednio z sekcji "Specyfikacja techniczna"</em>
            </div>
            
            <div class="search-form">
                <form method="POST">
                    <textarea name="ean_numbers" placeholder="Kody EAN lub linki w dowolnym formacie, np.:&#10;5901234567890&#10;www.castorama.pl/product/5901234567890_CAPL.prd&#10;castorama.pl/product/5901234567890.html&#10;/product/5901234567890_CAPL.prd" required><?= htmlspecialchars($_POST['ean_numbers'] ?? '') ?></textarea>
                    <button type="submit" class="btn-primary">Generuj karty techniczne</button>
                </form>
            </div>

            <?php if (isset($result)): ?>
                <?php if (isset($result['error'])): ?>
                    <div class="alert alert-error">
                        <strong>Błąd:</strong> <?= htmlspecialchars($result['error']) ?>
                    </div>
                <?php elseif (isset($result['message'])): ?>
                    <div class="alert alert-success">
                        <?= htmlspecialchars($result['message']) ?>
                    </div>
                <?php else: ?>
                    <div class="alert alert-success">
                        <strong>Sukces!</strong> Znaleziono: <?= $result['found_count'] ?> produktów
                        <?php if ($result['not_found_count'] > 0): ?>
                            | Nie znaleziono: <?= $result['not_found_count'] ?> produktów
                        <?php endif; ?>
                        
                        <div class="download-section">
                            <a href="<?= htmlspecialchars($result['fileurl']) ?>" download class="download-link">
                                📥 Pobierz wygenerowane karty techniczne
                            </a>
                        </div>
                        
                        <?php if (!empty($result['found_products'])): ?>
                            <div class="products-list">
                                <strong>Znalezione produkty:</strong>
                                <?php foreach ($result['found_products'] as $product): ?>
                                    <div class="product-item">
                                        ✅ EAN: <?= htmlspecialchars($product['ean']) ?> - <?= htmlspecialchars($product['title']) ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        
        <div class="sidebar">
            <div class="sidebar-title">Ostatnie pliki</div>
            
            <?php if (!empty($recent_files)): ?>
                <div class="recent-files">
                    <?php foreach ($recent_files as $file): ?>
                        <div class="recent-file-item">
                            <div class="recent-file-name"><?= htmlspecialchars($file['filename']) ?></div>
                            <div class="recent-file-info">
                                <?= $file['date'] ?> • <?= $file['size'] ?>
                            </div>
                            <a href="<?= htmlspecialchars($file['url']) ?>" download class="recent-file-link">📥 Pobierz</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="no-files">Brak wygenerowanych plików</div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
