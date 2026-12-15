@props(['active' => 'article-list'])

@php
    $projectId = (int) (request()->query('project_id') ?: session('geo_project_id'));
    $projectParams = $projectId > 0 ? ['project_id' => $projectId] : [];
    $items = [
        ['key' => 'article-list', 'label' => __('admin.articles.list_title'), 'route' => 'admin.articles.index', 'parameters' => $projectParams, 'active' => $active === 'article-list'],
        ['key' => 'topics', 'label' => '专题列表', 'route' => 'admin.topics.index', 'parameters' => $projectParams, 'active' => $active === 'topics'],
        ['key' => 'categories', 'label' => __('admin.button.category_manage'), 'route' => 'admin.categories.index', 'active' => $active === 'categories'],
        ['key' => 'review', 'label' => __('admin.button.review_center'), 'route' => 'admin.articles.index', 'parameters' => $projectParams + ['review_status' => 'pending'], 'fragment' => 'article-list', 'active' => $active === 'review'],
        ['key' => 'trash', 'label' => __('admin.button.trash'), 'route' => 'admin.articles.index', 'parameters' => $projectParams + ['trashed' => 1], 'active' => $active === 'trash'],
    ];
@endphp

<x-admin.v3.section-subnav
    :items="$items"
    :label="__('admin.articles.page_title')"
    name="articles"
    embedded
/>
