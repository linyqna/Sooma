document.addEventListener("DOMContentLoaded", () => {
  const dateList = document.getElementById("dateList");
  const monthLabel = document.getElementById("monthLabel");
  const scheduleList = document.getElementById("scheduleList");
  const dateStrip = document.querySelector(".date-strip");
  const prevWeekBtn = document.getElementById("previousWeek");
  const nextWeekBtn = document.getElementById("nextWeek");

  const ttMode = window.TIMETABLE_MODE || {};
  const isLoggedIn = Boolean(ttMode.isLoggedIn);
  const isRescheduleMode = Boolean(ttMode.isReschedule && ttMode.bookingId);
  const currentScheduleId = Number(ttMode.currentScheduleId || 0);
  const requiredAttendees = Math.max(1, Number(ttMode.attendeeCount || 1));

  const reschedModal = document.getElementById("rescheduleConfirmModal");
  const reschedNewClass = document.getElementById("reschedNewClass");
  const reschedNewCoach = document.getElementById("reschedNewCoach");
  const reschedNewDateTime = document.getElementById("reschedNewDateTime");
  const btnCancelReschedModal = document.getElementById("btnCancelReschedModal");
  const btnConfirmReschedModal = document.getElementById("btnConfirmReschedModal");
  let pendingRescheduleItem = null;

  const filters = {
    className: document.getElementById("classFilter"),
    level: document.getElementById("levelFilter"),
    instructor: document.getElementById("instructorFilter"),
  };

  let schedules = [];

  const MS_PER_DAY = 1000 * 60 * 60 * 24;
  const JAKARTA_TZ = "Asia/Jakarta";
  const jakartaDateFormatter = new Intl.DateTimeFormat("en-CA", {
    timeZone: JAKARTA_TZ,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  });

  const getTodayStart = () => {
    const parts = jakartaDateFormatter.formatToParts(new Date());
    const pick = (type) => Number(parts.find((p) => p.type === type).value);
    return new Date(pick("year"), pick("month") - 1, pick("day"));
  };

  const getDayDiff = (date, todayStart = getTodayStart()) => {
    const d = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    return Math.round((d.getTime() - todayStart.getTime()) / MS_PER_DAY);
  };

  const isBookableDayDiff = (diffDays) => diffDays >= 1 && diffDays <= 3;

  const prefersReducedMotion = () =>
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  const getVisibleDayCount = () => {
    if (window.matchMedia("(max-width: 360px)").matches) return 3;
    if (window.matchMedia("(max-width: 600px)").matches) return 4;
    if (window.matchMedia("(max-width: 900px)").matches) return 5;
    return 7;
  };

  let visibleDays = getVisibleDayCount();

  const applyVisibleDays = () => {
    dateList.style.setProperty("--tt-visible-days", String(visibleDays));
  };

  let weekStartDate = getTodayStart();
  let selectedDate = new Date(weekStartDate);

  function syncStickyOffsets() {
    const root = document.body;
    const header = document.querySelector(".site-header, .main-nav");
    if (header) {
      const position = window.getComputedStyle(header).position;
      if (position === "fixed" || position === "sticky") {
        const bottom = Math.ceil(header.getBoundingClientRect().bottom);
        root.style.setProperty("--tt-header-bottom", `${bottom}px`);
      }
    }
    if (dateStrip) {
      const height = Math.ceil(dateStrip.getBoundingClientRect().height);
      if (height > 0) root.style.setProperty("--tt-strip-h", `${height}px`);
    }
  }

  let stickySyncQueued = false;
  const queueStickySync = () => {
    if (stickySyncQueued) return;
    stickySyncQueued = true;
    requestAnimationFrame(() => {
      stickySyncQueued = false;
      syncStickyOffsets();
    });
  };

  const pad = (n) => String(n).padStart(2, "0");
  const iso = (d) =>
    `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

  const parseLocalDate = (dateStr) => {
    const [y, m, d] = dateStr.split("-").map(Number);
    const dt = new Date(y, m - 1, d);
    dt.setHours(0, 0, 0, 0);
    return dt;
  };

  const getStartDateTime = (item) => {
    const [h = 0, m = 0, s = 0] = String(item.start || "00:00")
      .split(":")
      .map(Number);
    return new Date(`${item.date}T${pad(h)}:${pad(m)}:${pad(s)}+07:00`);
  };

  const timeText = (t) => {
    const [h, m] = t.split(":").map(Number);
    return `${pad(h)}.${pad(m)}`;
  };

  const isUpcomingSchedule = (item, now = new Date()) => {
    if (!item.date || !item.start) return false;
    return getStartDateTime(item) > now;
  };

  const monthText = (d) =>
    d.toLocaleDateString("en-US", { month: "long", year: "numeric" });

  const longDate = (d) =>
    d.toLocaleDateString("en-US", {
      weekday: "short",
      day: "2-digit",
      month: "short",
      year: "numeric",
    });

  const formatModalDate = (dateStr) => {
    const d = parseLocalDate(dateStr);
    return d.toLocaleDateString("en-GB", {
      day: "2-digit",
      month: "short",
      year: "numeric",
    });
  };

  function closeRescheduleModal() {
    pendingRescheduleItem = null;
    if (!reschedModal) return;
    reschedModal.hidden = true;
    reschedModal.setAttribute("aria-hidden", "true");
  }

  async function submitReschedule(targetItem) {
    if (!targetItem) return;

    const hoursUntilStart =
      (getStartDateTime(targetItem).getTime() - Date.now()) / (1000 * 60 * 60);
    if (hoursUntilStart <= 24) {
      closeRescheduleModal();
      renderDates();
      renderSchedules();
      alert(
        "Rescheduling for this class is closed because it starts in less than 24 hours.",
      );
      return;
    }

    const endpoint = ttMode.endpoint || "../assets/api/reschedule.php";
    const fd = new FormData();
    fd.append("booking_id", String(ttMode.bookingId));
    fd.append("new_schedule_id", String(targetItem.scheduleId));
    fd.append("schedule_id", String(targetItem.scheduleId));
    fd.append("csrf", String(ttMode.csrf || ""));
    fd.append("csrf_token", String(ttMode.csrf || ""));

    if (btnConfirmReschedModal) {
      btnConfirmReschedModal.disabled = true;
      btnConfirmReschedModal.textContent = "Updating...";
    }

    try {
      const res = await fetch(endpoint, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
      });
      const rawText = await res.text();
      let data = {};
      try {
        data = JSON.parse(rawText);
      } catch (e) {
        throw new Error("Server returned non-JSON: " + rawText.slice(0, 250));
      }

      if (data.success === true || data.status === "ok") {
        window.location.href = data.redirect || "profile-schedule.php?rescheduled=1";
        return;
      }

      alert(data.message || "Unable to reschedule this booking. Please try another schedule.");
    } catch (err) {
      console.error("Reschedule failed:", err);
      alert(err.message || "Connection error while updating schedule. Please try again.");
    } finally {
      if (btnConfirmReschedModal) {
        btnConfirmReschedModal.disabled = false;
        btnConfirmReschedModal.textContent = "Confirm Reschedule";
      }
    }
  }

  function openRescheduleModal(item) {
    if (!reschedModal) {
      const ok = window.confirm(
        `Move booking ${ttMode.bookingCode || ""} to ${item.category} ${item.level} with ${item.instructor} on ${formatModalDate(item.date)} (${timeText(item.start)} - ${timeText(item.end)} WIB)?`
      );
      if (ok) submitReschedule(item);
      return;
    }

    pendingRescheduleItem = item;
    if (reschedNewClass) {
      reschedNewClass.textContent = `${item.category} ${item.level}`.trim();
    }
    if (reschedNewCoach) {
      reschedNewCoach.textContent = `Coach ${item.instructor}`;
    }
    if (reschedNewDateTime) {
      reschedNewDateTime.textContent = `${formatModalDate(item.date)} • ${timeText(item.start)} - ${timeText(item.end)} WIB`;
    }

    reschedModal.hidden = false;
    reschedModal.setAttribute("aria-hidden", "false");
  }

  if (btnCancelReschedModal) {
    btnCancelReschedModal.addEventListener("click", closeRescheduleModal);
  }
  if (btnConfirmReschedModal) {
    btnConfirmReschedModal.addEventListener("click", () => {
      if (pendingRescheduleItem) {
        submitReschedule(pendingRescheduleItem);
      }
    });
  }
  if (reschedModal) {
    reschedModal.addEventListener("click", (e) => {
      if (e.target === reschedModal) closeRescheduleModal();
    });
    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && !reschedModal.hidden) {
        closeRescheduleModal();
      }
    });
  }

  async function loadTimetableSchedules() {
    try {
      const res = await fetch("../admin/booking-schedule.php?public=1");
      const json = await res.json();
      if (json.success && Array.isArray(json.data)) {
        schedules = json.data
          .filter(
            (item) => String(item.classType || "").toLowerCase() !== "private",
          )
          .map((item) => ({
            scheduleId: item.scheduleId,
            date: item.date,
            start: item.startTime,
            end: item.endTime,
            instructor: item.instructor,
            className: item.shortClass,
            category: item.className,
            level: item.level,
            type: item.classType,
            price: item.price,
            slot: Number(item.bookedCount),
            capacity: Number(item.memberSlot),
          }));
      }
    } catch (err) {
      console.error("Failed to load timetable schedules:", err);
    }

    if (isRescheduleMode && currentScheduleId > 0) {
      const currentItem = schedules.find(
        (s) => Number(s.scheduleId) === currentScheduleId
      );
      if (currentItem && currentItem.date) {
        const schedDay = parseLocalDate(currentItem.date);
        const todayStart = getTodayStart();
        if (schedDay >= todayStart) {
          weekStartDate = new Date(todayStart);
          while (true) {
            const weekEnd = new Date(weekStartDate);
            weekEnd.setDate(weekEnd.getDate() + visibleDays);
            if (schedDay < weekEnd) break;
            weekStartDate = weekEnd;
          }
          selectedDate = new Date(schedDay);
        }
      }
    }

    renderDates();
    renderSchedules();
  }

  function renderDates() {
    applyVisibleDays();
    dateList.innerHTML = "";
    monthLabel.textContent = monthText(weekStartDate);

    const todayStart = getTodayStart();
    if (prevWeekBtn) {
      const isAtCurrentWeek = weekStartDate.getTime() <= todayStart.getTime();
      prevWeekBtn.disabled = isAtCurrentWeek;
      prevWeekBtn.style.opacity = isAtCurrentWeek ? "0.35" : "1";
      prevWeekBtn.style.cursor = isAtCurrentWeek ? "not-allowed" : "pointer";
      prevWeekBtn.setAttribute(
        "aria-label",
        visibleDays === 7 ? "Previous week" : `Previous ${visibleDays} days`,
      );
    }
    if (nextWeekBtn) {
      nextWeekBtn.setAttribute(
        "aria-label",
        visibleDays === 7 ? "Next week" : `Next ${visibleDays} days`,
      );
    }

    for (let i = 0; i < visibleDays; i++) {
      const date = new Date(weekStartDate);
      date.setDate(weekStartDate.getDate() + i);

      const diffDays = getDayDiff(date, todayStart);
      const bookableClass = isBookableDayDiff(diffDays)
        ? " is-bookable"
        : " is-unbookable";

      const button = document.createElement("button");
      button.type = "button";
      button.className =
        "date-card" +
        bookableClass +
        (iso(date) === iso(selectedDate) ? " selected" : "");
      button.setAttribute(
        "aria-pressed",
        iso(date) === iso(selectedDate) ? "true" : "false",
      );
      button.innerHTML = `
        <span class="date-day">${date.toLocaleDateString("en-US", { weekday: "short" })}</span>
        <strong class="date-number">${date.getDate()}</strong>
      `;

      button.addEventListener("click", () => {
        if (iso(date) === iso(selectedDate)) return;
        selectedDate = new Date(date);
        renderDates();
        renderSchedules();
        scrollToSelectedDay();
      });

      dateList.appendChild(button);
    }

    queueStickySync();
  }

  function buildBookingUrl(item) {
    const params = new URLSearchParams({
      scheduleId: item.scheduleId,
      date: item.date,
      start: item.start,
      end: item.end,
      instructor: item.instructor,
      className: item.className,
      category: item.category,
      level: item.level,
      type: item.type,
      price: item.price,
      slot: item.slot,
      capacity: item.capacity,
    });
    return `booking-detail.php?${params.toString()}`;
  }

  function promptLoginForItem(item) {
    const redirectTarget = "customer/" + buildBookingUrl(item);
    if (typeof window.openLoginRequiredModal === "function") {
      window.openLoginRequiredModal(redirectTarget);
    } else {
      window.location.href =
        "../login-regist/entry.php?page=login&redirect=" +
        encodeURIComponent(redirectTarget);
    }
  }

  function getScheduleBookingState(item, now, todayStart) {
    const startDateTime = getStartDateTime(item);
    const msUntilStart = startDateTime.getTime() - now.getTime();
    const hoursUntilStart = msUntilStart / (1000 * 60 * 60);

    const dayDiff = getDayDiff(parseLocalDate(item.date), todayStart);

    if (dayDiff > 3) {
      const daysUntilOpen = dayDiff - 3;
      return {
        mode: "upcoming",
        daysUntilOpen,
      };
    }

    if (dayDiff < 1) {
      return {
        mode: "unavailable",
      };
    }

    const neededSpots = isRescheduleMode ? requiredAttendees : 1;
    if (item.slot >= item.capacity || item.capacity - item.slot < neededSpots) {
      return {
        mode: "full",
      };
    }

    return {
      mode: "bookable",
    };
  }

  function renderSchedules() {
    scheduleList.innerHTML = "";
    const now = new Date();
    const todayStart = getTodayStart();

    for (let i = 0; i < visibleDays; i++) {
      const date = new Date(weekStartDate);
      date.setDate(weekStartDate.getDate() + i);
      const dayItems = schedules
        .filter((s) => s.date === iso(date))
        .filter((s) => isUpcomingSchedule(s, now))
        .filter(
          (s) =>
            !filters.className.value || s.className === filters.className.value,
        )
        .filter((s) => !filters.level.value || s.level === filters.level.value)
        .filter(
          (s) =>
            !filters.instructor.value ||
            s.instructor === filters.instructor.value,
        )
        .sort((a, b) => a.start.localeCompare(b.start));

      const section = document.createElement("section");
      section.className = "schedule-day schedule-day-enter";
      section.dataset.date = iso(date);
      const heading = document.createElement("h3");
      heading.className = "schedule-day-heading";
      heading.innerHTML = `<span>${longDate(date)}</span><small>${dayItems.length} ${dayItems.length === 1 ? "class" : "classes"}</small>`;
      section.appendChild(heading);

      if (!dayItems.length) {
        const empty = document.createElement("p");
        empty.className = "empty-schedule";
        empty.textContent = "No classes scheduled.";
        section.appendChild(empty);
      }

      dayItems.forEach((item) => {
        const isCurrentRescheduleSlot = Boolean(
          isRescheduleMode &&
          currentScheduleId > 0 &&
          Number(item.scheduleId) === currentScheduleId
        );

        const state = getScheduleBookingState(item, todayStart);
        const card = document.createElement("article");
        card.className =
          "schedule-card" +
          (isCurrentRescheduleSlot ? " schedule-card--current" : "");

        const currentTagHtml = isCurrentRescheduleSlot
          ? `<span class="schedule-current-tag">&#8635; Current Schedule</span>`
          : "";

        let actionHtml = "";
        if (isCurrentRescheduleSlot) {
          actionHtml = `<button class="schedule-action current-slot" type="button" disabled aria-disabled="true">Current Schedule</button>`;
        } else if (state.mode === "upcoming") {
          const dayUnit = state.daysUntilOpen === 1 ? "day" : "days";
          actionHtml = `
            <div class="schedule-upcoming-note">
              Upcoming in<br>
              <em>${state.daysUntilOpen} ${dayUnit}</em>
            </div>`;
        } else if (state.mode === "unavailable") {
          actionHtml = `<button class="schedule-action unavailable" type="button" disabled aria-disabled="true">Unavailable</button>`;
        } else if (state.mode === "full") {
          actionHtml = `<button class="schedule-action waitlist" type="button" disabled aria-disabled="true">Fully Booked</button>`;
        } else {
          const bookBtnLabel = isRescheduleMode ? "Select Schedule" : "Book Now";
          actionHtml = `<button class="schedule-action book" type="button">${bookBtnLabel}</button>`;
        }

        card.innerHTML = `
          <div class="schedule-time"><span>${timeText(item.start)} -</span><span>${timeText(item.end)} WIB</span>${currentTagHtml}</div>
          ${[
            ["Coach", item.instructor],
            ["Class", item.className],
            ["Category", item.category],
            ["Level", item.level],
            ["Slot", `${item.slot} / ${item.capacity}`],
          ]
            .map(
              ([title, value]) =>
                `<div class="schedule-detail"><span class="detail-label">${title}</span><span>${value}</span></div>`,
            )
            .join("")}
          ${actionHtml}`;

        if (!isCurrentRescheduleSlot && state.mode === "bookable") {
          const actionBtn = card.querySelector("button");
          const slotValueEl = card.querySelector(
            ".schedule-detail:last-of-type span:last-child",
          );

          actionBtn.addEventListener("click", async () => {
            if (actionBtn.disabled) return;

            const currentDayDiff = getDayDiff(
              parseLocalDate(item.date),
              getTodayStart(),
            );

            if (currentDayDiff < 1) {
              actionBtn.textContent = "Unavailable";
              actionBtn.classList.remove("book");
              actionBtn.classList.add("unavailable");
              actionBtn.disabled = true;
              actionBtn.setAttribute("aria-disabled", "true");
              alert(
                "Booking for this class is closed because same-day booking is not available.",
              );
              return;
            }

            if (!isLoggedIn) {
              promptLoginForItem(item);
              return;
            }

            if (isRescheduleMode) {
              openRescheduleModal(item);
              return;
            }

            const originalText = actionBtn.textContent;
            actionBtn.disabled = true;
            actionBtn.textContent = "Checking...";

            try {
              const fd = new FormData();
              fd.append("action", "init_hold");
              fd.append("schedule_id", item.scheduleId);
              fd.append("date", item.date);
              fd.append("start", item.start);
              fd.append("end", item.end);
              fd.append("instructor", item.instructor);
              fd.append("className", item.className);
              fd.append("category", item.category);
              fd.append("level", item.level);
              fd.append("type", item.type);
              fd.append("capacity", item.capacity);
              fd.append("qty", "1");

              const res = await fetch("api-hold-slot.php", {
                method: "POST",
                body: fd,
                credentials: "same-origin",
              });

              const rawText = await res.text();
              let data = {};
              try {
                data = JSON.parse(rawText);
              } catch (parseErr) {
                throw new Error(
                  "Server returned non-JSON: " + rawText.slice(0, 250),
                );
              }

              if (data.status === "unauthenticated") {
                promptLoginForItem(item);
                actionBtn.disabled = false;
                actionBtn.textContent = originalText;
                return;
              }

              if (data.status === "full") {
                alert(
                  "Oops, sorry! The last spot in your selected class has just been booked. Kindly choose another available class.",
                );
                item.slot = item.capacity;
                actionBtn.textContent = "Fully Booked";
                actionBtn.classList.remove("book");
                actionBtn.classList.add("waitlist");
                actionBtn.disabled = true;
                actionBtn.setAttribute("aria-disabled", "true");
                if (slotValueEl) {
                  slotValueEl.textContent = `${item.capacity} / ${item.capacity}`;
                }
                return;
              }

              if (data.status === "ok") {
                window.location.href = buildBookingUrl(item);
                return;
              }

              alert(data.message || "Unable to verify slot availability.");
              actionBtn.disabled = false;
              actionBtn.textContent = originalText;
            } catch (err) {
              console.error(err);
              alert(
                err.message ||
                  "Connection error while checking slot availability. Please try again.",
              );
              actionBtn.disabled = false;
              actionBtn.textContent = originalText;
            }
          });
        }

        section.appendChild(card);
      });

      scheduleList.appendChild(section);
    }
  }

  function scrollToSelectedDay() {
    const target = scheduleList.querySelector(
      `[data-date="${iso(selectedDate)}"]`,
    );
    if (!target) return;

    syncStickyOffsets();

    const style = window.getComputedStyle(target);
    const marginTop = parseFloat(style.scrollMarginTop) || 0;

    let animOffsetY = 0;
    if (style.transform && style.transform !== "none") {
      animOffsetY = new DOMMatrixReadOnly(style.transform).m42 || 0;
    }

    const top =
      window.scrollY + target.getBoundingClientRect().top - animOffsetY - marginTop;

    window.scrollTo({
      top: Math.max(0, top),
      behavior: prefersReducedMotion() ? "auto" : "smooth",
    });
  }

  prevWeekBtn.addEventListener("click", () => {
    const todayStart = getTodayStart();
    if (weekStartDate.getTime() <= todayStart.getTime()) return;

    weekStartDate.setDate(weekStartDate.getDate() - visibleDays);
    if (weekStartDate.getTime() < todayStart.getTime()) {
      weekStartDate = new Date(todayStart);
    }
    selectedDate = new Date(weekStartDate);
    renderDates();
    renderSchedules();
    scrollToSelectedDay();
  });

  nextWeekBtn.addEventListener("click", () => {
    weekStartDate.setDate(weekStartDate.getDate() + visibleDays);
    selectedDate = new Date(weekStartDate);
    renderDates();
    renderSchedules();
    scrollToSelectedDay();
  });

  Object.values(filters).forEach((select) =>
    select.addEventListener("change", () => {
      renderSchedules();
    }),
  );

  function ensureSelectedDateVisible() {
    const todayStart = getTodayStart();
    const windowEnd = new Date(weekStartDate);
    windowEnd.setDate(windowEnd.getDate() + visibleDays - 1);

    if (selectedDate.getTime() < weekStartDate.getTime()) {
      weekStartDate = new Date(selectedDate);
    } else if (selectedDate.getTime() > windowEnd.getTime()) {
      weekStartDate = new Date(selectedDate);
      weekStartDate.setDate(weekStartDate.getDate() - (visibleDays - 1));
    }

    if (weekStartDate.getTime() < todayStart.getTime()) {
      weekStartDate = new Date(todayStart);
    }
  }

  function handleViewportChange() {
    queueStickySync();

    const nextCount = getVisibleDayCount();
    if (nextCount === visibleDays) return;

    visibleDays = nextCount;
    ensureSelectedDateVisible();
    renderDates();
    renderSchedules();
  }

  window.addEventListener("resize", handleViewportChange);
  window.addEventListener("orientationchange", handleViewportChange);
  window.addEventListener("load", queueStickySync);
  syncStickyOffsets();

  loadTimetableSchedules();

  let lastTodayKey = iso(getTodayStart());

  setInterval(() => {
    const todayStart = getTodayStart();
    const todayKey = iso(todayStart);
    let needsDateRefresh = todayKey !== lastTodayKey;
    lastTodayKey = todayKey;

    if (weekStartDate.getTime() < todayStart.getTime()) {
      weekStartDate = new Date(todayStart);
      if (selectedDate.getTime() < todayStart.getTime()) {
        selectedDate = new Date(todayStart);
      }
      needsDateRefresh = true;
    }

    if (needsDateRefresh) renderDates();
    renderSchedules();
  }, 30000);
});