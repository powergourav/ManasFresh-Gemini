<?php use ManasFresh\Http\Page; ?>
<div class="container py-4" style="max-width:860px">
    <div class="mf-card p-4 p-md-5">
        <h1 class="h2 mf-serif mb-4"><?= Page::e($pageTitle ?? '') ?></h1>
        <div class="mf-prose"><?= $content ?? '' ?></div>
    </div>
</div>
