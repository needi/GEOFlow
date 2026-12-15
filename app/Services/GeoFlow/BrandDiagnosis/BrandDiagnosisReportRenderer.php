<?php

namespace App\Services\GeoFlow\BrandDiagnosis;

use App\Models\BrandDiagnosis;
use RuntimeException;

/**
 * 把合并后的报告 JSON 注入自包含 HTML 渲染器，输出客户可直接浏览/打印的页面。
 */
final class BrandDiagnosisReportRenderer
{
    private const DATA_SCRIPT = '<script id="report-data" type="application/json">{}</script>';

    private ?string $template = null;

    public function render(BrandDiagnosis $diagnosis): string
    {
        if (! $diagnosis->isCompleted()) {
            throw new RuntimeException('报告尚未生成完成');
        }

        $payload = array_merge($diagnosis->report, [
            'promotion' => $this->promotion(),
        ]);

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        );

        $html = $this->template();
        $html = str_replace(self::DATA_SCRIPT, '<script id="report-data" type="application/json">'.$json.'</script>', $html);
        $html = str_replace(
            '<title>GEO诊断报告</title>',
            '<title>'.e($diagnosis->brand_name).' · GEO 诊断报告</title>',
            $html,
        );
        $html = str_replace(
            '<meta charset="UTF-8">',
            '<meta charset="UTF-8">'."\n".'<meta name="robots" content="noindex, nofollow">',
            $html,
        );
        $notice = '<div id="geo-diagnosis-method-notice" role="note" style="position:relative;z-index:10;padding:12px 20px;background:#fff7ed;color:#7c2d12;border-bottom:1px solid #fed7aa;font:14px/1.5 system-ui,sans-serif;text-align:center;">平台提及情况为模型模拟估算，不代表对各平台进行了实时实测。'.
            ((bool) data_get($payload, 'meta.research.enabled')
                ? ' 本次使用 Tavily 搜索采集公开网页作为参考，来源见报告末尾。'
                : ' 本次未启用 Tavily 实时搜索；媒体、口碑及平台数据未经实时检索核验，请勿作为事实或客户承诺。').
            '</div>';
        $html = str_replace('<div class="dr-content">', '<div class="dr-content">'.$notice, $html);
        $html = preg_replace_callback(
            '~(<script id="report-data" type="application/json">)(.*?)(</script>)~s',
            static function (array $matches): string {
                $report = json_decode($matches[2], true);
                if (! is_array($report) || (bool) data_get($report, 'meta.research.enabled')) {
                    return $matches[0];
                }

                data_set($report, 'meta.research.unverifiedMediaHidden', true);
                foreach (['selfMedia', 'authoritativeMedia'] as $section) {
                    if (! is_array(data_get($report, "stages.INFRA_EVAL.$section"))) {
                        continue;
                    }
                    data_set($report, "stages.INFRA_EVAL.$section.items", []);
                    data_set($report, "stages.INFRA_EVAL.$section.totalCount", 0);
                    data_set($report, "stages.INFRA_EVAL.$section.platformBreakdown", (object) []);
                }

                foreach ([
                    'stages.SENTIMENT.negativeDetails',
                    'stages.SENTIMENT.issues',
                ] as $path) {
                    if (is_array(data_get($report, $path))) {
                        data_set($report, $path, []);
                    }
                }
                if (is_array(data_get($report, 'stages.SENTIMENT.keyDrivers'))) {
                    data_set($report, 'stages.SENTIMENT.keyDrivers.negative', []);
                }

                $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
                return $matches[1].$json.$matches[3];
            },
            $html,
        ) ?? $html;

        return $html;
    }

    private function template(): string
    {
        if ($this->template !== null) {
            return $this->template;
        }

        $path = resource_path('geo-diagnosis/report.html');
        if (! is_file($path)) {
            throw new RuntimeException('缺少报告模板 resources/geo-diagnosis/report.html');
        }

        return $this->template = (string) file_get_contents($path);
    }

    /** @return array<string,mixed> */
    private function promotion(): array
    {
        $config = (array) config('geoflow.brand_diagnosis.promotion', []);
        if (! (bool) ($config['enabled'] ?? false)) {
            return ['enabled' => false];
        }

        foreach (['content', 'consultation'] as $channel) {
            if (blank($config[$channel]['qrSrc'] ?? null)) {
                return ['enabled' => false];
            }
        }

        return [
            'enabled' => true,
            'brandName' => (string) ($config['brand_name'] ?? ''),
            'website' => (string) ($config['website'] ?? ''),
            'headline' => (string) ($config['headline'] ?? ''),
            'intro' => (string) ($config['intro'] ?? ''),
            'content' => (array) ($config['content'] ?? []),
            'consultation' => (array) ($config['consultation'] ?? []),
        ];
    }
}
