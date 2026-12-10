<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$isCustomerAuth = !empty($_SESSION['user_id']) || !empty($_SESSION['id']) || !empty($_SESSION['user']['user_id']);
?>

<?php if (!$isCustomerAuth): ?>
<style>
  .sw-auth-modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(24, 28, 25, 0.58);
    backdrop-filter: blur(3px);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    z-index: 9999;
    opacity: 0;
    visibility: hidden;
    transition: opacity 0.2s ease, visibility 0.2s ease;
  }
  .sw-auth-modal-overlay.is-open {
    opacity: 1;
    visibility: visible;
  }
  .sw-auth-modal {
    position: relative;
    width: 100%;
    max-width: 420px;
    background: #ffffff;
    border-radius: 18px;
    padding: 32px 28px 28px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.22);
    text-align: center;
    font-family: 'Montserrat', 'DM Sans', sans-serif;
    transform: translateY(10px);
    transition: transform 0.2s ease;
  }
  .sw-auth-modal-overlay.is-open .sw-auth-modal {
    transform: translateY(0);
  }
  .sw-auth-modal__close {
    position: absolute;
    top: 14px;
    right: 16px;
    background: none;
    border: none;
    font-size: 24px;
    line-height: 1;
    color: #6b7280;
    cursor: pointer;
  }
  .sw-auth-modal__eyebrow {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: #6f826a;
    margin: 0 0 8px;
  }
  .sw-auth-modal__title {
    font-size: 22px;
    font-weight: 700;
    color: #1f2421;
    margin: 0 0 10px;
  }
  .sw-auth-modal__desc {
    font-size: 14px;
    line-height: 1.6;
    color: #555b56;
    margin: 0 0 24px;
  }
  .sw-auth-modal__actions {
    display: flex;
    gap: 10px;
    justify-content: center;
  }
  .sw-auth-modal__btn {
    flex: 1;
    padding: 12px 16px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    border: 1px solid transparent;
    transition: opacity 0.15s ease, background-color 0.15s ease;
  }
  .sw-auth-modal__btn--ghost {
    background: #f3f4f2;
    color: #374151;
  }
  .sw-auth-modal__btn--ghost:hover {
    background: #e5e7eb;
  }
  .sw-auth-modal__btn--primary {
    background: #6f826a;
    color: #ffffff;
  }
  .sw-auth-modal__btn--primary:hover {
    opacity: 0.92;
  }
</style>

<div class="sw-auth-modal-overlay" id="swLoginRequiredModal" aria-hidden="true">
  <div class="sw-auth-modal" role="dialog" aria-modal="true" aria-labelledby="swAuthModalTitle">
    <button type="button" class="sw-auth-modal__close" id="swAuthModalClose" aria-label="Tutup">&times;</button>
    <p class="sw-auth-modal__eyebrow">Member Access</p>
    <h3 class="sw-auth-modal__title" id="swAuthModalTitle">Login Diperlukan</h3>
    <p class="sw-auth-modal__desc">
      Silakan login ke akun Sooma Wellness terlebih dahulu untuk melanjutkan proses booking atau pembelian paket.
    </p>
    <div class="sw-auth-modal__actions">
      <button type="button" class="sw-auth-modal__btn sw-auth-modal__btn--ghost" id="swAuthModalCancel">Later</button>
      <a href="../login-regist/entry.php?page=login" class="sw-auth-modal__btn sw-auth-modal__btn--primary" id="swAuthModalLoginLink">
        Ke Halaman Login
      </a>
    </div>
  </div>
</div>

<script>
(function () {
  const modal = document.getElementById('swLoginRequiredModal');
  const loginLink = document.getElementById('swAuthModalLoginLink');
  const closeBtn = document.getElementById('swAuthModalClose');
  const cancelBtn = document.getElementById('swAuthModalCancel');
  if (!modal || !loginLink) return;

  window.openLoginRequiredModal = function (redirectPath) {
    const baseUrl = '../login-regist/entry.php?page=login';
    loginLink.href = redirectPath
      ? baseUrl + '&redirect=' + encodeURIComponent(redirectPath)
      : baseUrl;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
  };

  function closeLoginModal() {
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
  }

  closeBtn?.addEventListener('click', closeLoginModal);
  cancelBtn?.addEventListener('click', closeLoginModal);
  modal.addEventListener('click', function (e) {
    if (e.target === modal) closeLoginModal();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('is-open')) {
      closeLoginModal();
    }
  });

  // Tangkap semua tombol/link yang memakai class .js-require-login
  document.addEventListener('click', function (e) {
    const trigger = e.target.closest('.js-require-login');
    if (!trigger) return;
    e.preventDefault();
    const redirectTarget = trigger.getAttribute('data-login-redirect') || '';
    window.openLoginRequiredModal(redirectTarget);
  });
})();
</script>
<?php endif; ?>