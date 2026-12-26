        </main>

        <footer class="app-footer">
            <span><?= escape((string) panel_config('app.name', 'H4CK3R Panel')) ?> · <?= escape(panel_admin_domain()) ?></span>
            <span class="mono"><?= date('Y-m-d') ?> / secure session</span>
        </footer>
    </div>
</div>

<div id="toastRoot" class="toast-root" aria-live="polite"></div>
<script src="<?= escape(asset_url('js/main.js')) ?>"></script>
</body>
</html>
