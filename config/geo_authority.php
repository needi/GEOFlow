<?php

/**
 * 信源权威分级规则（可运维调整，不需要改代码）。
 *
 * 分级顺序：项目信源清单（人工审核） > 顶级域 > 行业媒体 > 垂直平台 > 自媒体 > 未知。
 * 只有命中明确证据才升级；没有证据一律 unknown，不按「看着像」猜。
 */
return [
    // 顶级域后缀 → 等级（最长后缀优先，例如 gov.cn 优先于 cn）
    'tld_tiers' => [
        'high' => ['gov.cn', 'gov', 'edu.cn', 'edu', 'ac.cn', 'ac.uk', 'mil'],
    ],

    // 行业/权威媒体
    'industry_media' => [
        'high' => [
            'people.com.cn', 'xinhuanet.com', 'news.cn', 'cctv.com', 'chinadaily.com.cn',
            'gmw.cn', 'ce.cn', 'stdaily.com', 'chinanews.com.cn', 'cnr.cn',
        ],
        'medium' => [
            '36kr.com', 'huxiu.com', 'tmtpost.com', 'iyiou.com', 'jiemian.com', 'yicai.com',
            'caixin.com', 'thepaper.cn', 'jiqizhixin.com', 'sina.com.cn', 'sohu.com',
            '163.com', 'qq.com', 'ifeng.com',
        ],
    ],

    // 行业垂直平台（B2B、行业门户）
    'vertical_platform' => [
        'medium' => [
            '1688.com', 'hc360.com', 'foodmate.net', 'nongnet.com', 'cnhnb.com',
            'made-in-china.com', '3158.cn',
        ],
    ],

    // 自媒体 / UGC 平台
    'self_media' => [
        'low' => [
            'weibo.com', 'zhihu.com', 'xiaohongshu.com', 'douyin.com', 'bilibili.com',
            'toutiao.com', 'baijiahao.baidu.com', 'mp.weixin.qq.com', 'tieba.baidu.com',
            'jianshu.com', 'douban.com', 'kuaishou.com',
        ],
    ],
];
