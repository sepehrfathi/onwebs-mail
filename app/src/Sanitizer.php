<?php
/*
 * HTML e-mail sanitizer (allow-list). Output is additionally shown in a sandboxed iframe with a
 * CSP that forbids scripts, forms and (unless the user allows) remote images.
 */
declare(strict_types=1);

final class Sanitizer {
    private const DROP_WITH_CONTENT = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math', 'noscript',
        'template', 'title', 'head', 'meta', 'link', 'base', 'audio', 'video', 'source', 'track', 'canvas', 'select', 'textarea', 'button', 'input', 'xml'];
    private const ALLOWED = ['a', 'abbr', 'address', 'article', 'b', 'big', 'blockquote', 'body', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup',
        'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hr', 'html', 'i', 'img', 'ins', 'kbd', 'label', 'li', 'main', 'mark', 'nav', 'ol', 'p', 'pre', 'q', 's', 'samp', 'section', 'small', 'span',
        'strike', 'strong', 'style', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr'];
    private const ATTRS = ['align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'class', 'color', 'colspan', 'dir', 'face', 'height',
        'href', 'hspace', 'lang', 'rowspan', 'size', 'src', 'style', 'title', 'valign', 'vspace', 'width', 'start', 'type', 'background'];

    public bool $blockedRemote = false;

    /** @param array<string,string> $cidMap cid => data: URI */
    public function __construct(private bool $allowRemote = false, private array $cidMap = []) {}

    public function clean(string $html): string {
        if (trim($html) === '') return '';
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        $body = $doc->getElementsByTagName('body')->item(0);
        // keep <style> from <head> (CSS only; network use is still controlled by CSP)
        $styles = [];
        foreach (iterator_to_array($doc->getElementsByTagName('style')) as $st) $styles[] = $this->cleanCss($st->textContent);
        if (!$body) return '';
        $this->walk($body);
        $out = '';
        foreach ($body->childNodes as $c) $out .= $doc->saveHTML($c);
        $css = $styles ? '<style>' . implode("\n", $styles) . '</style>' : '';
        return $css . $out;
    }

    private function walk(DOMNode $node): void {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) { $node->removeChild($child); continue; }
            if (!$child instanceof DOMElement) continue;
            $tag = strtolower($child->nodeName);
            if (in_array($tag, self::DROP_WITH_CONTENT, true) || $tag === 'style') { $node->removeChild($child); continue; }
            if (!in_array($tag, self::ALLOWED, true)) {   // unwrap unknown element (e.g. form) but keep its text
                $this->walk($child);
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->nodeName); $val = $attr->nodeValue ?? '';
                if (!in_array($name, self::ATTRS, true)) { $child->removeAttribute($attr->nodeName); continue; }
                if ($name === 'style') { $child->setAttribute('style', $this->cleanCss($val)); continue; }
                if ($name === 'href') {
                    $v = trim($val);
                    if (preg_match('#^mailto:(.*)$#i', $v, $m)) {
                        $child->setAttribute('href', '/compose?to=' . rawurlencode(rawurldecode(explode('?', $m[1])[0])));
                        $child->setAttribute('target', '_top');
                    } elseif (preg_match('#^https?://#i', $v)) {
                        $child->setAttribute('target', '_blank');
                        $child->setAttribute('rel', 'noopener noreferrer nofollow');
                    } elseif (str_starts_with($v, '#')) {
                        // in-document anchor: harmless
                    } else $child->removeAttribute('href');
                    continue;
                }
                if ($name === 'src' || $name === 'background') {
                    $v = trim($val);
                    if (preg_match('#^cid:(.+)$#i', $v, $m)) {
                        $cid = trim(rawurldecode($m[1]), '<>');
                        if (isset($this->cidMap[$cid])) $child->setAttribute($name, $this->cidMap[$cid]); else $child->removeAttribute($name);
                    } elseif (preg_match('#^data:image/(png|jpe?g|gif|webp|bmp);base64,#i', $v)) {
                        // ok
                    } elseif (preg_match('#^(https?:)?//#i', $v)) {
                        if (!$this->allowRemote) { $this->blockedRemote = true; $child->removeAttribute($name); $child->setAttribute('data-blocked', '1'); }
                    } else $child->removeAttribute($name);
                }
            }
            $this->walk($child);
        }
    }

    private function cleanCss(string $css): string {
        $css = preg_replace('#/\*.*?\*/#s', '', $css);
        $css = preg_replace('#(expression|behavior|-moz-binding|javascript:|vbscript:|@import)#i', '', (string)$css);
        $self = $this;
        $css = preg_replace_callback('#url\(\s*([\'"]?)(.*?)\1\s*\)#i', function ($m) use ($self) {
            $u = trim($m[2]);
            if (preg_match('#^cid:(.+)$#i', $u, $c) && isset($this->cidMap[trim($c[1], '<>')])) return 'url("' . $this->cidMap[trim($c[1], '<>')] . '")';
            if (preg_match('#^data:image/#i', $u)) return $m[0];
            if (preg_match('#^(https?:)?//#i', $u) && $this->allowRemote) return 'url("' . str_replace(['"', '\\'], '', $u) . '")';
            if (preg_match('#^(https?:)?//#i', $u)) $self->blockedRemote = true;
            return 'none';
        }, (string)$css);
        return str_replace(['<', '>'], '', (string)$css);
    }
}
