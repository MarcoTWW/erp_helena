(function () {
    var root = document.documentElement;
    var sidebarToggles = document.querySelectorAll('[data-sidebar-toggle]');
    var sidebarOverlay = document.querySelector('[data-sidebar-overlay]');
    var sidebarLinks = document.querySelectorAll('.menu-link');
    var sidebar = document.getElementById('appSidebar');
    var desktopMedia = window.matchMedia('(min-width: 992px)');
    var SIDEBAR_KEY = 'erpHelenaSidebarCollapsed';

    function isDesktop() {
        return desktopMedia.matches;
    }

    function setDesktopCollapsed(value) {
        root.classList.toggle('sidebar-collapsed', value);
        try {
            localStorage.setItem(SIDEBAR_KEY, value ? '1' : '0');
        } catch (error) {
            // Ignore localStorage issues in restricted browser modes.
        }
    }

    function closeMobileSidebar() {
        root.classList.remove('sidebar-open');
    }

    function openMobileSidebar() {
        root.classList.add('sidebar-open');
    }

    function applyStoredSidebarState() {
        if (!isDesktop()) {
            root.classList.remove('sidebar-collapsed');
            return;
        }

        try {
            var stored = localStorage.getItem(SIDEBAR_KEY);
            if (stored === '1') {
                root.classList.add('sidebar-collapsed');
            }
        } catch (error) {
            // Ignore localStorage issues.
        }
    }

    sidebarToggles.forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (isDesktop()) {
                setDesktopCollapsed(!root.classList.contains('sidebar-collapsed'));
                return;
            }

            if (root.classList.contains('sidebar-open')) {
                closeMobileSidebar();
            } else {
                openMobileSidebar();
            }
        });
    });

    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', closeMobileSidebar);
    }

    if (sidebar) {
        sidebar.addEventListener('click', function (event) {
            event.stopPropagation();
        });
    }

    sidebarLinks.forEach(function (link) {
        link.addEventListener('click', function () {
            if (!isDesktop()) {
                closeMobileSidebar();
            }
        });
    });

    desktopMedia.addEventListener('change', function () {
        if (isDesktop()) {
            closeMobileSidebar();
            applyStoredSidebarState();
        } else {
            root.classList.remove('sidebar-collapsed');
        }
    });

    applyStoredSidebarState();

    function onlyDigits(value) {
        return (value || '').replace(/\D/g, '');
    }

    function maskCpf(value) {
        var digits = onlyDigits(value).slice(0, 11);
        if (digits.length <= 3) return digits;
        if (digits.length <= 6) return digits.replace(/(\d{3})(\d+)/, '$1.$2');
        if (digits.length <= 9) return digits.replace(/(\d{3})(\d{3})(\d+)/, '$1.$2.$3');
        return digits.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4');
    }

    function maskPhone(value) {
        var digits = onlyDigits(value).slice(0, 11);
        if (digits.length <= 2) return digits;
        if (digits.length <= 6) return digits.replace(/(\d{2})(\d+)/, '($1) $2');
        if (digits.length <= 10) return digits.replace(/(\d{2})(\d{4})(\d+)/, '($1) $2-$3');
        return digits.replace(/(\d{2})(\d{5})(\d+)/, '($1) $2-$3');
    }

    var cpfInputs = document.querySelectorAll('input[data-mask="cpf"]');
    var phoneInputs = document.querySelectorAll('input[data-mask="phone"]');

    cpfInputs.forEach(function (input) {
        input.addEventListener('input', function () {
            input.value = maskCpf(input.value);
        });
    });

    phoneInputs.forEach(function (input) {
        input.addEventListener('input', function () {
            input.value = maskPhone(input.value);
        });
    });

    var clientForms = document.querySelectorAll('form[data-client-form]');
    clientForms.forEach(function (form) {
        form.addEventListener('submit', function (event) {
            var cpfInput = form.querySelector('input[name="cpf"]');
            var phoneInput = form.querySelector('input[name="telefone"]');
            var birthInput = form.querySelector('input[name="data_nascimento"]');

            if (cpfInput) {
                var cpfDigits = onlyDigits(cpfInput.value);
                if (cpfDigits.length > 0 && cpfDigits.length !== 11) {
                    alert('CPF invalido. Informe 11 digitos ou deixe em branco.');
                    event.preventDefault();
                    cpfInput.focus();
                    return;
                }
            }

            if (phoneInput) {
                var phoneDigits = onlyDigits(phoneInput.value);
                if (phoneDigits.length < 10 || phoneDigits.length > 11) {
                    alert('Telefone invalido. Use DDD e numero com 10 ou 11 digitos.');
                    event.preventDefault();
                    phoneInput.focus();
                    return;
                }
            }

            if (birthInput && birthInput.value) {
                var birthDate = new Date(birthInput.value + 'T00:00:00');
                var today = new Date();
                today.setHours(0, 0, 0, 0);
                if (birthDate > today) {
                    alert('Data de nascimento nao pode ser no futuro.');
                    event.preventDefault();
                    birthInput.focus();
                }
            }
        });
    });

    var autoHideAlerts = document.querySelectorAll('.alert[data-auto-hide="true"]');
    autoHideAlerts.forEach(function (alertElement) {
        var timeoutMs = parseInt(alertElement.getAttribute('data-auto-hide-ms') || '3000', 10);
        if (!Number.isFinite(timeoutMs) || timeoutMs < 0) {
            timeoutMs = 3000;
        }

        window.setTimeout(function () {
            alertElement.style.transition = 'opacity 0.35s ease, transform 0.35s ease';
            alertElement.style.opacity = '0';
            alertElement.style.transform = 'translateY(-4px)';

            window.setTimeout(function () {
                if (alertElement.parentNode) {
                    alertElement.parentNode.removeChild(alertElement);
                }
            }, 380);
        }, timeoutMs);
    });

    var appointmentPanel = document.querySelector('[data-appointment-day-panel]');
    if (appointmentPanel) {
        var dayMapScript = document.getElementById('appointments-day-map');
        var dayMap = {};
        var dayLinks = document.querySelectorAll('.appointment-day-filter[data-day-date]');
        var dayList = appointmentPanel.querySelector('[data-day-list]');
        var dayEmpty = appointmentPanel.querySelector('[data-day-empty]');
        var dayCountLabel = appointmentPanel.querySelector('[data-day-count-label]');
        var clearDayLink = document.querySelector('[data-appointment-clear-day]');
        var selectedDate = appointmentPanel.getAttribute('data-selected-date') || '';

        if (dayMapScript) {
            try {
                dayMap = JSON.parse(dayMapScript.textContent || '{}');
            } catch (error) {
                dayMap = {};
            }
        }

        function formatDateBr(dateValue) {
            if (!dateValue || !/^\d{4}-\d{2}-\d{2}$/.test(dateValue)) {
                return '';
            }

            var parts = dateValue.split('-');
            return parts[2] + '/' + parts[1] + '/' + parts[0];
        }

        function statusClass(status) {
            if (status === 'Concluído') return 'status-concluido';
            if (status === 'Cancelado') return 'status-cancelado';
            return 'status-agendado';
        }

        function updateSelectedState(dateValue) {
            dayLinks.forEach(function (link) {
                var active = dateValue !== '' && link.getAttribute('data-day-date') === dateValue;
                link.classList.toggle('is-selected', active);

                var weekColumn = link.closest('.week-day-column');
                if (weekColumn) {
                    weekColumn.classList.toggle('is-selected', active);
                }
            });
        }

        function renderDayPanel(dateValue, syncUrl) {
            var items = dateValue ? (dayMap[dateValue] || []) : [];
            selectedDate = dateValue || '';

            updateSelectedState(selectedDate);

            if (!dayList || !dayEmpty || !dayCountLabel) {
                return;
            }

            dayList.innerHTML = '';

            if (selectedDate === '') {
                dayEmpty.classList.remove('d-none');
                dayEmpty.textContent = 'Escolha um dia no calendario para ver os atendimentos sem recarregar.';
                dayList.classList.add('d-none');
                dayCountLabel.textContent = 'Selecione um dia';
            } else if (items.length === 0) {
                dayEmpty.classList.remove('d-none');
                dayEmpty.textContent = 'Nenhum agendamento para ' + formatDateBr(selectedDate) + '.';
                dayList.classList.add('d-none');
                dayCountLabel.textContent = '0 agendamento(s)';
            } else {
                items.forEach(function (item) {
                    var li = document.createElement('li');
                    li.className = 'appointment-day-item';

                    var top = document.createElement('div');
                    top.className = 'appointment-day-item-top';

                    var dot = document.createElement('span');
                    dot.className = 'status-dot ' + statusClass(item.status || 'Agendado');
                    top.appendChild(dot);

                    var time = document.createElement('strong');
                    time.textContent = item.time || '--:--';
                    top.appendChild(time);

                    var status = document.createElement('span');
                    status.className = 'text-muted small';
                    status.textContent = item.status || 'Agendado';
                    top.appendChild(status);

                    li.appendChild(top);

                    var main = document.createElement('p');
                    main.className = 'mb-1';
                    main.textContent = (item.client || 'Cliente') + ' - ' + (item.service || 'Servico');
                    li.appendChild(main);

                    if (item.notes) {
                        var notes = document.createElement('small');
                        notes.className = 'text-muted';
                        notes.textContent = item.notes;
                        li.appendChild(notes);
                    }

                    dayList.appendChild(li);
                });

                dayEmpty.classList.add('d-none');
                dayList.classList.remove('d-none');
                dayCountLabel.textContent = items.length + ' agendamento(s) em ' + formatDateBr(selectedDate);
            }

            if (syncUrl) {
                var url = new URL(window.location.href);
                var view = appointmentPanel.getAttribute('data-appointment-view') || 'month';
                var month = appointmentPanel.getAttribute('data-appointment-month') || '';
                var week = appointmentPanel.getAttribute('data-appointment-week') || '';

                url.searchParams.set('page', 'appointments');
                url.searchParams.set('appointment_view', view);
                if (month) {
                    url.searchParams.set('appointment_month', month);
                }
                if (view === 'week' && week) {
                    url.searchParams.set('appointment_week', week);
                } else {
                    url.searchParams.delete('appointment_week');
                }

                if (selectedDate) {
                    url.searchParams.set('appointment_day', selectedDate);
                } else {
                    url.searchParams.delete('appointment_day');
                }

                window.history.replaceState({}, '', url.toString());
            }
        }

        dayLinks.forEach(function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                renderDayPanel(link.getAttribute('data-day-date') || '', true);
            });
        });

        if (clearDayLink) {
            clearDayLink.addEventListener('click', function (event) {
                event.preventDefault();
                renderDayPanel('', true);
            });
        }

        renderDayPanel(selectedDate, false);
    }

    var appointmentForm = document.querySelector('form input[name="action"][value="create_appointment"]');
    if (appointmentForm) {
        var appointmentFormEl = appointmentForm.closest('form');
        var repeatIntervalInput = appointmentFormEl ? appointmentFormEl.querySelector('[data-repeat-interval]') : null;
        var repeatModeSelect = appointmentFormEl ? appointmentFormEl.querySelector('[data-repeat-mode]') : null;
        var repeatCountInput = appointmentFormEl ? appointmentFormEl.querySelector('[data-repeat-count]') : null;
        var repeatModeRow = appointmentFormEl ? appointmentFormEl.querySelector('[data-repeat-mode-row]') : null;
        var repeatCountRow = appointmentFormEl ? appointmentFormEl.querySelector('[data-repeat-count-row]') : null;

        function syncRepeatFields() {
            var interval = repeatIntervalInput ? parseInt(repeatIntervalInput.value || '0', 10) : 0;
            var hasRepeat = !isNaN(interval) && interval > 0;

            if (repeatModeRow) {
                repeatModeRow.classList.toggle('d-none', !hasRepeat);
            }

            if (repeatCountRow) {
                var mode = repeatModeSelect ? repeatModeSelect.value : 'count';
                repeatCountRow.classList.toggle('d-none', !hasRepeat || mode === 'permanent');
            }
        }

        if (repeatIntervalInput) {
            repeatIntervalInput.addEventListener('input', syncRepeatFields);
            repeatIntervalInput.addEventListener('change', syncRepeatFields);
        }
        if (repeatModeSelect) {
            repeatModeSelect.addEventListener('change', syncRepeatFields);
        }

        syncRepeatFields();
    }

    var financeForm = document.querySelector('form input[name="action"][value="create_finance"], form input[name="action"][value="update_finance"]');
    if (financeForm) {
        var financeFormEl = financeForm.closest('form');
        var financeTypeSelect = financeFormEl ? financeFormEl.querySelector('[data-finance-type]') : null;
        var expenseTypeRow = financeFormEl ? financeFormEl.querySelector('[data-expense-type-row]') : null;
        var productSelect = financeFormEl ? financeFormEl.querySelector('[data-product-link-select]') : null;
        var productQtyRow = financeFormEl ? financeFormEl.querySelector('[data-product-qty-row]') : null;

        function syncFinanceDynamicFields() {
            var isExpense = financeTypeSelect && financeTypeSelect.value === 'Despesa';
            var hasProduct = productSelect && productSelect.value !== '';

            if (expenseTypeRow) {
                expenseTypeRow.classList.toggle('d-none', !isExpense);
            }

            if (productQtyRow) {
                productQtyRow.classList.toggle('d-none', !hasProduct);
            }
        }

        if (financeTypeSelect) {
            financeTypeSelect.addEventListener('change', syncFinanceDynamicFields);
        }
        if (productSelect) {
            productSelect.addEventListener('change', syncFinanceDynamicFields);
        }

        syncFinanceDynamicFields();
    }

    if (window.location.hash === '#client-record') {
        var clientRecord = document.getElementById('client-record');
        if (clientRecord) {
            clientRecord.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }
})();
