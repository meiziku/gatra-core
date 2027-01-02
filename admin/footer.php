    </main>
  </div>
</div>

<?php
$rawAiFooterCfg = function_exists('get_setting') ? get_setting('ai_config') : null;
$aiFooterCfg = $rawAiFooterCfg ? json_decode($rawAiFooterCfg, true) : [];
$aiWidgetEnabled = is_array($aiFooterCfg) && array_key_exists('enabled', $aiFooterCfg) ? !empty($aiFooterCfg['enabled']) : true;
?>
<script src="../assets/js/main.js?v=<?= filemtime(__DIR__ . '/../assets/js/main.js') ?>" defer></script>
<script src="../assets/js/excel-filter.js?v=<?= filemtime(__DIR__ . '/../assets/js/excel-filter.js') ?>" defer></script>
<?php if ($aiWidgetEnabled): ?>
<script src="../assets/js/ai-assistant.js?v=<?= filemtime(__DIR__ . '/../assets/js/ai-assistant.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
