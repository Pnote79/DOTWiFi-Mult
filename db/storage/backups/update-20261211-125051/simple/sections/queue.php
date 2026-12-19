<section>
<h2>?? Queue</h2>
<?php foreach ([
    'QUEUE_PARENT' => 'Queue Parent',
    'QUEUE_FULL'   => 'Queue Full/Paket Utama',
    'QUEUE_TRIAL'  => 'Queue Trial',
] as $key => $label): ?>
<label class="f">
<span><?= e($label) ?> <span class="tag"><?= e($key) ?></span></span>
<input name="<?= e($key) ?>" <?= badAttr($errs, $key) ?>
       value="<?= e((string)($c[$key] ?? '')) ?>">
<?= errFor($errs, $key) ?>
</label>
<?php endforeach; ?>
</section>