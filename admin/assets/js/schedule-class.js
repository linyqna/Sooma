document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('scheduleModal');
    const modalTitle = document.getElementById('modalTitle');
    const closeModalBtn = document.getElementById('closeScheduleModal');
    const cancelScheduleBtn = document.getElementById('cancelSchedule');
    const scheduleForm = document.getElementById('scheduleForm');
    const modalDateEl = document.getElementById('modalDate');
    const weekLabel = document.getElementById('weekLabel');
    const prevWeekBtn = document.getElementById('previousWeek');
    const nextWeekBtn = document.getElementById('nextWeek');
    const calendarDays = document.getElementById('calendarDays');
    const calendarBody = document.getElementById('calendarBody');
    const timeLabels = document.getElementById('timeLabels');
    const classSelect = document.getElementById('classSelect');
    const classPriceInput = document.getElementById('classPriceInput');
    const formErrorEl = document.getElementById('formError');
    const toastEl = document.getElementById('scheduleToast');
    const csrfInput = document.getElementById('csrfToken');

    function getCsrfToken() {
        return csrfInput ? csrfInput.value : '';
    }

    const ADMIN_LOGIN_URL = '../login-regist/index.php?page=login';
    let isRedirectingToLogin = false;

    function redirectToAdminLogin() {
        if (isRedirectingToLogin) return;
        isRedirectingToLogin = true;
        showToast('Your admin session has expired. Redirecting to login...');
        setTimeout(() => {
            window.location.href = ADMIN_LOGIN_URL;
        }, 1200);
    }

    function isAdminSessionError(res, json) {
        if (res.status === 401) return true;
        return res.status === 403 && Boolean(json && json.data && json.data.reason === 'admin_required');
    }

    if (!calendarBody || !weekLabel) {
        console.error('Elemen kalender utama tidak ditemukan di DOM.');
        return;
    }

    const coachColors = {
        Bintari: '#A3B2A1',
        Grace: '#FF9F50',
        Alifa: '#F4D66D',
        Bunga: '#A98BC4',
        Ulung: '#EFA2A8',
        Vanessa: '#65AFA5',
        Vanes: '#65AFA5'
    };

    let schedules = [];
    let selectedDate = '';
    let selectedTime = '';
    let isEditMode = false;
    let isConfirmDelete = false;

    const JAKARTA_TZ = 'Asia/Jakarta';
    const jakartaDateFormatter = new Intl.DateTimeFormat('en-CA', {
        timeZone: JAKARTA_TZ,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit'
    });

    function getJakartaTodayStart() {
        const parts = jakartaDateFormatter.formatToParts(new Date());
        const pick = (type) => Number(parts.find((p) => p.type === type).value);
        return new Date(pick('year'), pick('month') - 1, pick('day'));
    }

    function getJakartaDayDiff(dateOrIso) {
        const target = typeof dateOrIso === 'string'
            ? (() => {
                const [y, m, d] = dateOrIso.split('-').map(Number);
                return new Date(y, m - 1, d);
            })()
            : new Date(dateOrIso.getFullYear(), dateOrIso.getMonth(), dateOrIso.getDate());
        const todayStart = getJakartaTodayStart();
        return Math.round((target.getTime() - todayStart.getTime()) / (1000 * 60 * 60 * 24));
    }

    const today = getJakartaTodayStart();

    function showToast(message) {
        if (!toastEl) {
            alert(message);
            return;
        }
        toastEl.textContent = message;
        toastEl.classList.add('show');
        setTimeout(() => {
            toastEl.classList.remove('show');
        }, 3000);
    }

    function resetActionButtonState() {
        if (!cancelScheduleBtn) return;
        isConfirmDelete = false;
        cancelScheduleBtn.disabled = false;
        cancelScheduleBtn.classList.remove('is-confirming');
        cancelScheduleBtn.textContent = isEditMode ? 'Delete' : 'Cancel';
    }

    function syncPriceFromClass() {
        if (!classSelect || !classPriceInput) return;
        const selectedOption = classSelect.options[classSelect.selectedIndex];
        if (selectedOption && selectedOption.dataset.price) {
            classPriceInput.value = selectedOption.dataset.price;
        }
    }

    if (classSelect) {
        classSelect.addEventListener('change', syncPriceFromClass);
        syncPriceFromClass();
    }

    function getStartOfWeek(date) {
        const start = new Date(date);
        const day = start.getDay();
        const diff = day === 0 ? -6 : 1 - day;

        start.setDate(start.getDate() + diff);
        start.setHours(0, 0, 0, 0);

        return start;
    }

    let currentDate = getStartOfWeek(today);

    const startHour = 7;
    const endHour = 19;
    const hours = [];
    for (let i = startHour; i <= endHour; i++) {
        hours.push(`${String(i).padStart(2, '0')}:00`);
    }

    function formatDateForStorage(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');

        return `${year}-${month}-${day}`;
    }

    function formatDateForModal(dateString) {
        const [year, month, day] = dateString.split('-').map(Number);
        const date = new Date(year, month - 1, day);

        return date.toLocaleDateString('en-GB', {
            weekday: 'long',
            day: 'numeric',
            month: 'short',
            year: 'numeric'
        });
    }

    function parseScheduleDateTime(dateString, timeString) {
        const [year, month, day] = dateString.split('-').map(Number);
        const [h, m] = timeString.split(':').map(Number);
        return new Date(year, month - 1, day, h, m || 0, 0);
    }

    function timeToHoursFloat(timeStr) {
        const [h, m] = timeStr.split(':').map(Number);
        return h + (m || 0) / 60;
    }

    function renderTimeLabels() {
        if (timeLabels) {
            timeLabels.innerHTML = hours
                .map(hour => `<div class="time-label">${hour}</div>`)
                .join('');
        }
    }

    function getWeekDates(startDate) {
        const monday = getStartOfWeek(startDate);
        const dates = [];

        for (let i = 0; i < 7; i++) {
            const date = new Date(monday);
            date.setDate(monday.getDate() + i);
            dates.push(date);
        }

        return dates;
    }

    async function loadSchedules() {
        try {
            const res = await fetch('booking-schedule.php', {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const json = await res.json();
            if (res.status === 401 || res.status === 403) {
                redirectToAdminLogin();
                return;
            }
            if (json.success && Array.isArray(json.data)) {
                schedules = json.data;
            } else {
                showToast(json.message || 'Failed to load schedules.');
            }
        } catch (err) {
            console.error('Failed to load schedules:', err);
        }
        renderCalendar();
    }

    function renderCalendar() {
        renderTimeLabels();

        const nowWib = new Date();
        const todayMidnight = getJakartaTodayStart();

        const weekDates = getWeekDates(currentDate);
        const weekDateStrings = weekDates.map(formatDateForStorage);

        weekLabel.textContent =
            `${weekDates[0].toLocaleDateString('en-GB', {
                day: 'numeric',
                month: 'short',
                year: 'numeric'
            })} - ${weekDates[6].toLocaleDateString('en-GB', {
                day: 'numeric',
                month: 'short',
                year: 'numeric'
            })}`;

        if (calendarDays) {
            calendarDays.innerHTML = weekDates.map(date => {
                const isToday = date.getTime() === todayMidnight.getTime();
                const formattedDay = date.toLocaleDateString('en-GB', {
                    weekday: 'long',
                    day: 'numeric'
                });

                return `<div class="calendar-day-header ${isToday ? 'is-today' : ''}">${formattedDay}</div>`;
            }).join('');
        }

        const gridCellsHtml = hours.map(hour =>
            weekDates.map(date => {
                const dateStr = formatDateForStorage(date);
                const isUnavailableSlot = getJakartaDayDiff(date) < 1;

                return `
                    <div
                        class="calendar-cell ${isUnavailableSlot ? 'is-past' : ''}"
                        data-date="${dateStr}"
                        data-time="${hour}"
                        data-unavailable="${isUnavailableSlot ? '1' : '0'}"
                        tabindex="${isUnavailableSlot ? '-1' : '0'}"
                        role="button"
                        aria-disabled="${isUnavailableSlot ? 'true' : 'false'}"
                        aria-label="Add schedule on ${dateStr} at ${hour}">
                    </div>
                `;
            }).join('')
        ).join('');

        weekLabel.textContent =
            `${weekDates[0].toLocaleDateString('en-GB', {
                day: 'numeric',
                month: 'short',
                year: 'numeric'
            })} - ${weekDates[6].toLocaleDateString('en-GB', {
                day: 'numeric',
                month: 'short',
                year: 'numeric'
            })}`;

        if (calendarDays) {
            calendarDays.innerHTML = weekDates.map(date => {
                const isToday = date.getTime() === todayMidnight.getTime();
                const formattedDay = date.toLocaleDateString('en-GB', {
                    weekday: 'long',
                    day: 'numeric'
                });

                return `<div class="calendar-day-header ${isToday ? 'is-today' : ''}">${formattedDay}</div>`;
            }).join('');
        }

        const maxGridEndHour = endHour + 1; 

        const eventsHtml = schedules
            .filter(item => weekDateStrings.includes(item.date))
            .map(item => {
                const colIndex = weekDateStrings.indexOf(item.date);
                const rawStart = timeToHoursFloat(item.startTime);
                const rawEnd = timeToHoursFloat(item.endTime);

                const clampedStart = Math.max(startHour, Math.min(rawStart, maxGridEndHour - 0.5));
                const clampedEnd = Math.max(clampedStart + 0.5, Math.min(rawEnd, maxGridEndHour));

                const startOffset = clampedStart - startHour;
                const duration = clampedEnd - clampedStart;

                const instructorKey = String(item.instructor || '').trim().replace(/^coach\s+/i, '');
                const bgColor = coachColors[instructorKey] || coachColors[item.instructor] || '#A3B2A1';
                const isPrivate = String(item.classType || '').toLowerCase().includes('private');
                const isPastDue = isPrivate && Boolean(item.isPastDue || Number(item.pastDueCount || 0) > 0);

                const statusText = isPastDue
                    ? 'Paid Past Due'
                    : `${item.bookedCount}/${item.memberSlot} Participants`;

                return `
                    <div
                        class="schedule-event${isPrivate ? ' is-private' : ''}${isPastDue ? ' is-past-due' : ''}"
                        data-schedule-id="${item.scheduleId}"
                        style="--col: ${colIndex}; --start: ${startOffset}; --len: ${duration}; --coach-color: ${bgColor};"
                        title="${item.className}${isPrivate ? ' (Private)' : ''} - Coach ${item.instructor} (${item.startTime} - ${item.endTime}) • ${statusText}">
                        <div class="event-title">${item.className}${isPrivate ? ' &bull; Private' : ''}</div>
                        <small>${statusText}</small>
                    </div>
                `;
            }).join('');

        calendarBody.innerHTML = gridCellsHtml + eventsHtml;

        if (prevWeekBtn) prevWeekBtn.disabled = false;
        if (nextWeekBtn) nextWeekBtn.disabled = false;
    }

    function openAddModal(dateString, timeString) {
        if (!modal || !scheduleForm) return;

        isEditMode = false;
        selectedDate = dateString;
        selectedTime = timeString;

        if (modalTitle) modalTitle.textContent = 'Add New Schedule';
        if (formErrorEl) {
            formErrorEl.hidden = true;
            formErrorEl.textContent = '';
        }

        scheduleForm.reset();
        resetActionButtonState();

        modalDateEl.textContent = formatDateForModal(selectedDate);
        scheduleForm.elements.scheduleDate.value = selectedDate;
        scheduleForm.elements.scheduleId.value = '';
        scheduleForm.elements.startTime.value = selectedTime;

        const [h, m] = selectedTime.split(':').map(Number);
        const endTime = new Date(2000, 0, 1, h, m);
        endTime.setHours(endTime.getHours() + 1);

        scheduleForm.elements.endTime.value =
            `${String(endTime.getHours()).padStart(2, '0')}:${String(endTime.getMinutes()).padStart(2, '0')}`;

        syncPriceFromClass();
        modal.hidden = false;
        document.body.classList.add('modal-open');
    }

    function openEditModal(scheduleItem) {
        if (!modal || !scheduleForm || !scheduleItem) return;

        if (getJakartaDayDiff(scheduleItem.date) < 1) {
            showToast('Today\'s or past schedules cannot be edited.');
            return;
        }

        isEditMode = true;
        selectedDate = scheduleItem.date;
        selectedTime = scheduleItem.startTime;

        if (modalTitle) modalTitle.textContent = 'Edit Schedule';
        if (formErrorEl) {
            formErrorEl.hidden = true;
            formErrorEl.textContent = '';
        }

        resetActionButtonState();

        modalDateEl.textContent = formatDateForModal(scheduleItem.date);
        scheduleForm.elements.scheduleDate.value = scheduleItem.date;
        scheduleForm.elements.scheduleId.value = scheduleItem.scheduleId;
        scheduleForm.elements.classId.value = scheduleItem.classId;
        scheduleForm.elements.classType.value = scheduleItem.classType;
        scheduleForm.elements.instructorId.value = scheduleItem.instructorId;
        scheduleForm.elements.memberSlot.value = scheduleItem.memberSlot;
        scheduleForm.elements.startTime.value = scheduleItem.startTime;
        scheduleForm.elements.endTime.value = scheduleItem.endTime;
        scheduleForm.elements.level.value = scheduleItem.level;

        syncPriceFromClass();
        modal.hidden = false;
        document.body.classList.add('modal-open');
    }

    function closeModal() {
        if (modal) modal.hidden = true;
        document.body.classList.remove('modal-open');

        isEditMode = false;
        resetActionButtonState();

        if (scheduleForm) {
            scheduleForm.reset();
            syncPriceFromClass();
        }
        if (formErrorEl) {
            formErrorEl.hidden = true;
            formErrorEl.textContent = '';
        }

        selectedDate = '';
        selectedTime = '';
    }

    async function handleCancelOrDeleteClick() {
        if (!isEditMode) {
            closeModal();
            return;
        }

        if (!isConfirmDelete) {
            isConfirmDelete = true;
            cancelScheduleBtn.textContent = 'Confirm?';
            cancelScheduleBtn.classList.add('is-confirming');
            return;
        }

        const scheduleId = scheduleForm.elements.scheduleId.value;
        if (!scheduleId) {
            showToast('Invalid schedule ID.');
            return;
        }

        cancelScheduleBtn.disabled = true;

        try {
            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('scheduleId', scheduleId);
            formData.append('csrf_token', getCsrfToken());

            const res = await fetch('booking-schedule.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': getCsrfToken() },
                body: formData
            });
            const json = await res.json();

            if (isAdminSessionError(res, json)) {
                redirectToAdminLogin();
                return;
            }

            if (!json.success) {
                if (formErrorEl) {
                    formErrorEl.textContent = json.message || 'Failed to delete schedule.';
                    formErrorEl.hidden = false;
                } else {
                    showToast(json.message || 'Failed to delete schedule.');
                }
                resetActionButtonState();
                return;
            }

            closeModal();
            await loadSchedules();
            showToast(json.message || 'Schedule deleted successfully.');
        } catch (err) {
            console.error('Error deleting schedule:', err);
            showToast('Network or server error while deleting schedule.');
            resetActionButtonState();
        }
    }

    calendarBody.addEventListener('click', event => {
        const eventCard = event.target.closest('.schedule-event');
        if (eventCard) {
            const scheduleId = Number(eventCard.dataset.scheduleId);
            const found = schedules.find(s => s.scheduleId === scheduleId);
            if (found) openEditModal(found);
            return;
        }

        const cell = event.target.closest('.calendar-cell');
        if (!cell) return;

        if (cell.dataset.unavailable === '1') {
            showToast('Schedules can only be added starting tomorrow (H+1). Same-day scheduling is closed.');
            return;
        }

        openAddModal(cell.dataset.date, cell.dataset.time);
    });

    calendarBody.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const cell = event.target.closest('.calendar-cell');
        if (!cell) return;

        event.preventDefault();
        if (cell.dataset.unavailable === '1') {
            showToast('Schedules can only be added starting tomorrow (H+1). Same-day scheduling is closed.');
            return;
        }

        openAddModal(cell.dataset.date, cell.dataset.time);
    });

    if (closeModalBtn) {
        closeModalBtn.addEventListener('click', closeModal);
    }

    if (cancelScheduleBtn) {
        cancelScheduleBtn.addEventListener('click', handleCancelOrDeleteClick);
    }

    if (modal) {
        modal.addEventListener('click', event => {
            if (isEditMode && isConfirmDelete && event.target !== cancelScheduleBtn) {
                resetActionButtonState();
            }
        });
    }

    if (scheduleForm) {
        scheduleForm.addEventListener('submit', async event => {
            event.preventDefault();

            if (!selectedDate || !selectedTime) {
                showToast('Please select a calendar cell first.');
                return;
            }

            const formData = new FormData(scheduleForm);
            formData.set('scheduleDate', selectedDate);
            formData.set('action', formData.get('scheduleId') ? 'update' : 'create');
            formData.set('csrf_token', getCsrfToken());

            try {
                const res = await fetch('booking-schedule.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': getCsrfToken() },
                    body: formData
                });
                const json = await res.json();

                if (isAdminSessionError(res, json)) {
                    redirectToAdminLogin();
                    return;
                }

                if (!json.success) {
                    if (formErrorEl) {
                        formErrorEl.textContent = json.message || 'Failed to save schedule.';
                        formErrorEl.hidden = false;
                    } else {
                        showToast(json.message || 'Failed to save schedule.');
                    }
                    return;
                }

                closeModal();
                await loadSchedules();
                showToast(json.message || 'New Schedule is Added!');
            } catch (err) {
                console.error('Error submitting schedule:', err);
                showToast('Network or server error while saving schedule.');
            }
        });
    }

    if (prevWeekBtn) {
        prevWeekBtn.addEventListener('click', () => {
            currentDate.setDate(currentDate.getDate() - 7);
            renderCalendar();
        });
    }

    if (nextWeekBtn) {
        nextWeekBtn.addEventListener('click', () => {
            currentDate.setDate(currentDate.getDate() + 7);
            renderCalendar();
        });
    }

    loadSchedules();
});