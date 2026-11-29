/* ---- Mobile Navigation ---- */
const navToggle = document.querySelector('.nav-toggle');
const mainNav = document.querySelector('.main-nav');

if (navToggle && mainNav) {
  navToggle.addEventListener('click', () => {
    const isOpen = mainNav.classList.toggle('is-open');
    navToggle.setAttribute('aria-expanded', String(isOpen));
  });

  mainNav.querySelectorAll('a').forEach(link => {
    link.addEventListener('click', () => {
      mainNav.classList.remove('is-open');
      navToggle.setAttribute('aria-expanded', 'false');
    });
  });
}


/* ---- Active Navigation on Scroll ---- */
const sections = document.querySelectorAll(
  '#home, #about, #classes, #offers, #timetable, #contact'
);

const navLinks = document.querySelectorAll('.main-nav a');

function updateActiveNav() {
  let currentSection = 'home';

  sections.forEach(section => {
    if (window.scrollY >= section.offsetTop - 150) {
      currentSection = section.id;
    }
  });

  navLinks.forEach(link => {
    const isActive =
      link.getAttribute('href') === `#${currentSection}`;

    link.classList.toggle('active', isActive);

    if (isActive) {
      link.setAttribute('aria-current', 'location');
    } else {
      link.removeAttribute('aria-current');
    }
  });
}

if (sections.length && navLinks.length) {
  window.addEventListener('scroll', updateActiveNav);
  updateActiveNav();
}


/* ---- Studio Gallery Carousel ---- */
(() => {
  const gallery = document.querySelector('.studio-gallery');

  if (!gallery) return;

  const previousButton = gallery.querySelector('.gallery-prev');
  const nextButton = gallery.querySelector('.gallery-next');

  if (!previousButton || !nextButton) return;

  const roleClasses = [
    'gallery-left',
    'gallery-main',
    'gallery-right'
  ];

  const images = gallery.querySelectorAll(
    '.gallery-left, .gallery-main, .gallery-right'
  );

  if (images.length !== 3) return;

  // Add a common class to all gallery images.
  images.forEach(image => {
    image.classList.add('gallery-photo');
  });

  let isAnimating = false;

  // Change the visual role of an image.
  function setImageRole(image, role) {
    image.classList.remove(...roleClasses);
    image.classList.add(`gallery-${role}`);
  }

  // Rotate image positions after the animation finishes.
  function finishMove(direction) {

    // Get the current image elements based on their visual positions.
    // This is important because their positions change after every click.
    const leftImage = gallery.querySelector('.gallery-left');
    const mainImage = gallery.querySelector('.gallery-main');
    const rightImage = gallery.querySelector('.gallery-right');

    if (!leftImage || !mainImage || !rightImage) return;

    if (direction === 'next') {

      // RIGHT -> CENTER
      // CENTER -> LEFT
      // LEFT -> RIGHT

      setImageRole(leftImage, 'right');
      setImageRole(mainImage, 'left');
      setImageRole(rightImage, 'main');

    } else {

      // LEFT -> CENTER
      // CENTER -> RIGHT
      // RIGHT -> LEFT

      setImageRole(leftImage, 'main');
      setImageRole(mainImage, 'right');
      setImageRole(rightImage, 'left');

    }

    // Remove temporary animation classes.
    // The new image roles now match their final positions.
    gallery.classList.remove('is-next', 'is-prev');

    previousButton.disabled = false;
    nextButton.disabled = false;

    isAnimating = false;
  }


  // Handle gallery movement.
  function moveGallery(direction) {

    // Prevent multiple clicks during animation.
    if (isAnimating) return;

    isAnimating = true;

    previousButton.disabled = true;
    nextButton.disabled = true;

    // Respect reduced motion settings.
    const prefersReducedMotion =
      window.matchMedia &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (prefersReducedMotion) {
      finishMove(direction);
      return;
    }

    // Get the current center image.
    const centerImage = gallery.querySelector('.gallery-main');

    let isFinished = false;
    let fallbackTimer;

    // Finish the animation only once.
    function completeAnimation() {

      if (isFinished) return;

      isFinished = true;

      clearTimeout(fallbackTimer);

      finishMove(direction);
    }

    // Listen for the end of the CSS transform transition.
    if (centerImage) {

      centerImage.addEventListener('transitionend', event => {

        if (
          event.target === centerImage &&
          event.propertyName === 'transform'
        ) {
          completeAnimation();
        }

      }, { once: true });

    }

    // Fallback in case transitionend does not fire.
    fallbackTimer = window.setTimeout(
      completeAnimation,
      950
    );

    // Start the animation on the next browser frame.
    window.requestAnimationFrame(() => {

      gallery.classList.add(
        direction === 'next' ? 'is-next' : 'is-prev'
      );

    });
  }


  // LEFT ARROW:
  // The left image moves to the center and becomes larger.
  previousButton.addEventListener('click', () => {
    moveGallery('prev');
  });


  // RIGHT ARROW:
  // The right image moves to the center and becomes larger.
  nextButton.addEventListener('click', () => {
    moveGallery('next');
  });

})();


/* ---- Pop-up Claim Voucher Modal ---- */
const voucherModal = document.getElementById('voucher-modal');
const voucherClose = document.getElementById('voucher-close');

const voucherStatusEl = document.getElementById('voucher-modal-status');
const voucherTitleEl = document.getElementById('voucher-modal-title');
const voucherDetailEl = document.getElementById('voucher-modal-detail');
const voucherLabelEl = document.getElementById('voucher-label-text');
const voucherCodeEl = document.getElementById('voucher-code-text');
const voucherNoteEl = document.getElementById('voucher-note-text');

const voucherClaimBtn = document.getElementById('voucher-claim-btn');

const openOfferButtons = document.querySelectorAll('.js-open-offer');


if (voucherModal && openOfferButtons.length) {

  let pendingVoucherCode = '';
  let isVoucherClaimed = false;


  // Display voucher before being claimed.
  function renderUnclaimedState(title, detail, code) {

    pendingVoucherCode = code;
    isVoucherClaimed = false;

    voucherStatusEl.textContent = 'Exclusive Offer';

    voucherTitleEl.textContent = title;
    voucherDetailEl.textContent = detail;

    voucherLabelEl.textContent =
      'Tekan tombol Claim untuk mendapatkan kode voucher:';

    voucherCodeEl.textContent = '••••••••';
    voucherCodeEl.classList.add('is-masked');

    voucherClaimBtn.textContent = 'Claim';
    voucherClaimBtn.classList.remove('is-claimed');

    voucherNoteEl.innerHTML =
      'Kode voucher dapat digunakan pada metode <strong>Drop-in Payment</strong> saat pemesanan kelas.';

  }


  // Display voucher after being claimed.
  function renderClaimedState(code) {

    isVoucherClaimed = true;

    voucherStatusEl.textContent = 'Offer Claimed';
    voucherLabelEl.textContent = 'Your voucher:';

    voucherCodeEl.textContent = code;
    voucherCodeEl.classList.remove('is-masked');

    voucherClaimBtn.textContent = 'Copy';
    voucherClaimBtn.classList.add('is-claimed');

    voucherNoteEl.innerHTML =
      'Kode berhasil diklaim & disalin! Masukkan pada kolom <strong>Input voucher</strong> di <strong>Drop-in Payment</strong>.';

  }


  // Close voucher modal.
  function closeVoucherModal() {

    voucherModal.classList.remove('is-open');
    voucherModal.setAttribute('aria-hidden', 'true');

  }


  // 1. Open voucher modal when clicking Claim Offer Now.
  openOfferButtons.forEach(btn => {

    btn.addEventListener('click', () => {

      const code = btn.dataset.code || '';
      const title = btn.dataset.title || 'Special Offer';
      const detail = btn.dataset.detail || '';

      const claimedList = JSON.parse(
        localStorage.getItem('claimedVouchers') || '[]'
      );

      renderUnclaimedState(title, detail, code);

      // Check whether the voucher has already been claimed.
      if (claimedList.includes(code)) {
        renderClaimedState(code);
      }

      voucherModal.classList.add('is-open');
      voucherModal.setAttribute('aria-hidden', 'false');

    });

  });


  // 2. Claim voucher and copy the voucher code.
  voucherClaimBtn?.addEventListener('click', () => {

    if (!pendingVoucherCode) return;

    if (!isVoucherClaimed) {

      const claimedList = JSON.parse(
        localStorage.getItem('claimedVouchers') || '[]'
      );

      if (!claimedList.includes(pendingVoucherCode)) {

        claimedList.push(pendingVoucherCode);

        localStorage.setItem(
          'claimedVouchers',
          JSON.stringify(claimedList)
        );

      }

      renderClaimedState(pendingVoucherCode);

      // Copy voucher code to clipboard.
      if (navigator.clipboard) {

        navigator.clipboard
          .writeText(pendingVoucherCode)
          .catch(() => {});

      }

      voucherClaimBtn.textContent = 'Claimed & Copied!';

      setTimeout(() => {
        voucherClaimBtn.textContent = 'Copy';
      }, 2000);

    } else if (navigator.clipboard) {

      navigator.clipboard.writeText(pendingVoucherCode).then(() => {

        voucherClaimBtn.textContent = 'Copied!';

        setTimeout(() => {
          voucherClaimBtn.textContent = 'Copy';
        }, 2000);

      });

    }

  });


  // Close modal using close button.
  voucherClose?.addEventListener('click', closeVoucherModal);


  // Close modal when clicking outside the modal content.
  voucherModal.addEventListener('click', event => {

    if (event.target === voucherModal) {
      closeVoucherModal();
    }

  });


  // Close modal using Escape key.
  document.addEventListener('keydown', event => {

    if (
      event.key === 'Escape' &&
      voucherModal.classList.contains('is-open')
    ) {
      closeVoucherModal();
    }

  });

}