<?php
use App\Controllers\Public\JobController;

$areaSlug = $area['slug'] ?? '';
$areaName = $area['name'] ?? '';
$regionLinks = array_intersect_key($branches, array_flip(['tan-huong', 'cai-lay', 'cho-gao']));
$photo = match ($areaSlug) {
    'cai-lay', 'cho-gao' => [$areaSlug, 'Nhà máy ' . $areaName],
    default => ['tan-huong-2', 'Nhà máy Tân Hương 2'],
};
?>
<section class="tg-container pt-14 lg:pt-20" data-jobs-intro="<?= e($areaSlug) ?>"
         data-jobs-title="<?= e($page['title']) ?>" data-jobs-canonical="<?= e($page['canonical']) ?>"
         data-jobs-description="<?= e($page['description']) ?>" data-jobs-reset-url="<?= e(url($jobsPath)) ?>">
  <div class="page-intro">
    <div>
      <nav aria-label="Breadcrumb" class="text-[14px] text-muted">
        <a href="<?= url('') ?>" class="transition-colors hover:text-accent">Trang chủ</a>
        <span class="mx-1.5" aria-hidden="true">/</span>
        <?php if ($area === null): ?>
        <span class="text-body" aria-current="page">Việc làm</span>
        <?php else: ?>
        <a href="<?= url('jobs') ?>" class="transition-colors hover:text-accent">Việc làm</a>
        <span class="mx-1.5" aria-hidden="true">/</span>
        <span class="text-body" aria-current="page"><?= e($areaName) ?></span>
        <?php endif; ?>
      </nav>

      <h1 class="mt-4 max-w-[900px] text-[clamp(2rem,4.4vw,3rem)] font-medium leading-[1.15] tracking-[-0.02em] text-ink">
        <?= e('Việc làm tại ' . ($area === null ? 'TEX-GIANG' : $areaName)) ?>
      </h1>
      <p class="mt-4 max-w-[62ch] text-[18px] leading-[1.6] text-muted">
        <?php if ($area === null): ?>
        Lọc việc làm theo địa điểm, khối hoặc bộ phận.
        <?php if ($regionLinks !== []): ?>
        Xem việc làm tại
        <?php foreach ($regionLinks as $slug => $name): ?>
        <a href="<?= e(url(JobController::REGION_PATH . $slug)) ?>" class="inline-block text-body underline underline-offset-2 hover:text-accent" data-jobs-link><?= e($name) ?></a><?= $slug === array_key_last($regionLinks) ? '.' : ',' ?>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php else: ?>
        Tìm các vị trí đang tuyển tại khu <?= e($areaName) ?>.
        <?php if (!empty($area['address'])): ?>
        Địa chỉ nhà máy: <?= e((string) $area['address']) ?>.
        <?php endif; ?>
        <a href="<?= url('apply') . '?vung=' . rawurlencode($areaSlug) ?>" class="inline-block text-body underline underline-offset-2 hover:text-accent" data-tg-apply-page-link>Nộp hồ sơ tại <?= e($areaName) ?></a>.
        <?php endif; ?>
      </p>
    </div>
    <figure class="intro-photo">
      <img src="<?= asset('images/company/' . $photo[0] . '.webp') ?>" width="360" height="300" alt="<?= e($photo[1] . ' trong hệ thống TEX-GIANG') ?>" fetchpriority="high">
      <figcaption><?= e($photo[1]) ?> · TEX-GIANG</figcaption>
    </figure>
  </div>
</section>
