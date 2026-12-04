document.addEventListener('DOMContentLoaded', () => {
    const btnEditAvatar    = document.getElementById('btnEditAvatar');
    const avatarInput      = document.getElementById('avatarInput');
    const avatarUploadForm = document.getElementById('avatarUploadForm');
    const avatarWrap       = document.querySelector('.profile-card__avatar-wrap');

    if (btnEditAvatar && avatarInput && avatarUploadForm) {
        btnEditAvatar.addEventListener('click', () => {
            avatarInput.click();
        });

        avatarInput.addEventListener('change', () => {
            if (avatarInput.files && avatarInput.files.length > 0) {
                if (avatarWrap) {
                    avatarWrap.classList.add('is-uploading');
                }
                avatarUploadForm.submit();
            }
        });
    }

    const setPeekButton = (btn, shown) => {
        const icon = btn.querySelector('i');
        if (icon) {
            icon.className = shown ? 'ph ph-eye-slash' : 'ph ph-eye';
        }
        const label = shown ? 'Hide password' : 'Show password';
        btn.setAttribute('aria-pressed', shown ? 'true' : 'false');
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
    };
    const accountItems = document.querySelectorAll('.account-item');

    accountItems.forEach((item) => {
        const viewEl      = item.querySelector('.account-view');
        const formWrap    = item.querySelector('.account-form-wrap');
        const btnEdit     = item.querySelector('.js-edit-account');
        const btnCancel   = item.querySelector('.js-cancel-account');
        const input       = item.querySelector('.inline-input');
        const form        = formWrap ? formWrap.querySelector('form') : null;
        const passErrorEl = formWrap ? formWrap.querySelector('.js-password-error') : null;

        if (!viewEl || !formWrap || !btnEdit || !btnCancel) return;
        const peekInputBtns = formWrap.querySelectorAll('.js-peek-input');

        const setPasswordError = (msg) => {
            if (!passErrorEl) return;
            if (msg) {
                passErrorEl.textContent = msg;
                passErrorEl.removeAttribute('hidden');
            } else {
                passErrorEl.textContent = '';
                passErrorEl.setAttribute('hidden', '');
            }
        };

        const resetInputPeek = () => {
            peekInputBtns.forEach((btn) => {
                const fieldWrap  = btn.closest('.password-field');
                const fieldInput = fieldWrap ? fieldWrap.querySelector('.inline-input') : null;
                if (fieldInput) {
                    fieldInput.type = 'password';
                }
                setPeekButton(btn, false);
            });
        };

        peekInputBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                const fieldWrap  = btn.closest('.password-field');
                const fieldInput = fieldWrap ? fieldWrap.querySelector('.inline-input') : null;
                if (!fieldInput) return;

                const show = fieldInput.type === 'password';
                fieldInput.type = show ? 'text' : 'password';
                setPeekButton(btn, show);
                fieldInput.focus();
            });
        });

        if (item.dataset.accountField === 'password' && form) {
            form.addEventListener('submit', (e) => {
                const currentInput = formWrap.querySelector('input[name="current_password"]');
                const newInput     = formWrap.querySelector('input[name="password"]');

                if (currentInput && currentInput.value === '') {
                    e.preventDefault();
                    setPasswordError('Please enter your current password.');
                    currentInput.focus();
                    return;
                }
                if (newInput && newInput.value.length < 6) {
                    e.preventDefault();
                    setPasswordError('New password must be at least 6 characters.');
                    newInput.focus();
                    return;
                }
                if (currentInput && newInput && currentInput.value === newInput.value) {
                    e.preventDefault();
                    setPasswordError('New password must be different from your current password.');
                    newInput.focus();
                    return;
                }
                setPasswordError('');
            });
        }

        btnEdit.addEventListener('click', () => {
            accountItems.forEach((other) => {
                if (other !== item) {
                    other.querySelector('.account-view')?.removeAttribute('hidden');
                    other.querySelector('.account-form-wrap')?.setAttribute('hidden', '');
                }
            });

            viewEl.setAttribute('hidden', '');
            formWrap.removeAttribute('hidden');
            if (input) {
                input.focus();
            }
        });

        btnCancel.addEventListener('click', () => {
            resetInputPeek();
            setPasswordError('');
            if (item.dataset.accountField === 'password') {
                formWrap.querySelectorAll('input.inline-input').forEach((inp) => {
                    inp.value = '';
                });
            }
            formWrap.setAttribute('hidden', '');
            viewEl.removeAttribute('hidden');
        });
    });

    const btnEditPersonal   = document.getElementById('btnEditPersonal');
    const btnCancelPersonal = document.getElementById('btnCancelPersonal');
    const personalViewMode  = document.getElementById('personalViewMode');
    const personalEditMode  = document.getElementById('personalEditMode');

    if (btnEditPersonal && btnCancelPersonal && personalViewMode && personalEditMode) {
        btnEditPersonal.addEventListener('click', () => {
            personalViewMode.setAttribute('hidden', '');
            personalEditMode.removeAttribute('hidden');
            btnEditPersonal.setAttribute('hidden', '');
            document.getElementById('inputName')?.focus();
        });

        btnCancelPersonal.addEventListener('click', () => {
            personalEditMode.setAttribute('hidden', '');
            personalViewMode.removeAttribute('hidden');
            btnEditPersonal.removeAttribute('hidden');
        });
    }
});