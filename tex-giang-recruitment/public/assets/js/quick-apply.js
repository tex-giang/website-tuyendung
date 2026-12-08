/**
 * TEX-GIANG — Trang nộp hồ sơ nhanh (/tuyen-dung, layout độc lập)
 * Chọn nhà máy trước → danh sách vị trí lọc theo đúng tin đang tuyển của khu đó.
 * Option vị trí do server render kèm data-branch; JS chỉ ẩn/hiện theo khu.
 */
(function () {
  'use strict';

  var form = document.getElementById('gf-form');
  if (!form) return;

  var branchRadios = form.querySelectorAll('input[name="branch_slug"]');
  var select = document.getElementById('gf-position');
  var hint = document.getElementById('gf-position-hint');

  if (!select) return;

  // Lưu toàn bộ option server render để dựng lại khi đổi nhà máy.
  var allOptions = Array.prototype.slice.call(select.options).map(function (option) {
    return {
      value: option.value,
      label: option.textContent.trim(),
      branch: option.getAttribute('data-branch') || '',
      isPlaceholder: option.value === ''
    };
  });

  function checkedBranch() {
    for (var i = 0; i < branchRadios.length; i++) {
      if (branchRadios[i].checked) return branchRadios[i].value;
    }
    return '';
  }

  function rebuild(selectedValue) {
    var branch = checkedBranch();
    var matched = 0;

    select.innerHTML = '';

    allOptions.forEach(function (item) {
      if (item.isPlaceholder) {
        var placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = branch ? '— Chọn vị trí —' : '— Chọn nhà máy trước —';
        select.appendChild(placeholder);
        return;
      }
      if (!branch || item.branch !== branch) return;

      var option = document.createElement('option');
      option.value = item.value;
      option.textContent = item.label;
      if (item.branch) option.setAttribute('data-branch', item.branch);
      select.appendChild(option);
      matched++;
    });

    select.disabled = !branch;
    if (branch && selectedValue) {
      select.value = selectedValue;
      if (select.value !== selectedValue) select.value = '';
    }

    if (hint) {
      if (!branch) {
        hint.textContent = 'Chọn nhà máy trước để xem vị trí đang tuyển tại khu đó.';
      } else if (matched === 0) {
        hint.textContent = 'Nhà máy này chưa có vị trí đang tuyển — vui lòng chọn nhà máy khác hoặc liên hệ ban tuyển dụng.';
      } else {
        hint.textContent = matched + ' vị trí đang tuyển tại nhà máy này.';
      }
    }
  }

  branchRadios.forEach(function (radio) {
    radio.addEventListener('change', function () { rebuild(''); });
  });

  // ---- Bắt buộc đồng ý điều khoản mới cho phép gửi hồ sơ ----
  var termsBox = document.getElementById('gf-terms');
  var submitBtn = form.querySelector('button[type="submit"]');
  if (termsBox && submitBtn) {
    var syncTerms = function () {
      submitBtn.disabled = !termsBox.checked;
      if (!termsBox.checked) {
        submitBtn.setAttribute('title', 'Vui lòng đồng ý để nhân sự liên hệ về hồ sơ');
        submitBtn.setAttribute('aria-disabled', 'true');
      } else {
        submitBtn.removeAttribute('title');
        submitBtn.removeAttribute('aria-disabled');
      }
    };
    termsBox.addEventListener('change', syncTerms);
    syncTerms();
  }
  // Giữ lựa chọn cũ khi server trả lại form kèm lỗi.
  rebuild(select.value);
})();

/* ---------------------------------------------------------------------------
 * Tệp CV (không bắt buộc).
 * Chỉ báo trạng thái tệp đã chọn; KHÔNG chặn submit vì gửi hồ sơ không kèm CV
 * vẫn hợp lệ. Tệp quá lớn thì báo trước để ứng viên khỏi mất công chờ.
 * ------------------------------------------------------------------------- */
(function () {
  'use strict';

  var input = document.querySelector('[data-cv-input]');
  if (!input) return;

  var status = document.querySelector('[data-cv-status]');
  var clearBtn = document.querySelector('[data-cv-clear]');
  var maxBytes = parseInt(input.getAttribute('data-cv-max'), 10) || 10 * 1024 * 1024;

  function formatSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return Math.round(bytes / 1024) + ' KB';
    return (bytes / 1024 / 1024).toFixed(1) + ' MB';
  }

  function setStatus(text, isError) {
    if (!status) return;
    status.textContent = text;
    status.hidden = text === '';
    status.classList.toggle('gf-hint--error', !!isError);
  }

  function sync() {
    var file = input.files && input.files[0];
    if (clearBtn) clearBtn.hidden = !file;

    if (!file) {
      setStatus('', false);
      return;
    }

    if (file.size > maxBytes) {
      setStatus('Tệp ' + formatSize(file.size) + ' vượt quá 10 MB. Vui lòng chọn tệp nhỏ hơn — hồ sơ vẫn gửi được nếu bỏ trống mục này.', true);
      return;
    }

    setStatus('Đã chọn: ' + file.name + ' · ' + formatSize(file.size), false);
  }

  input.addEventListener('change', sync);

  if (clearBtn) {
    clearBtn.addEventListener('click', function () {
      input.value = '';
      sync();
      input.focus();
    });
  }

  // Nếu trình duyệt không gửi được tệp (quá lớn / mất kết nối) thì PHP nhận
  // $_FILES rỗng — bỏ tệp để hồ sơ vẫn gửi được.
  var form = document.getElementById('gf-form');
  if (form) {
    form.addEventListener('submit', function () {
      var file = input.files && input.files[0];
      if (file && file.size > maxBytes) {
        input.value = '';
        sync();
      }
    });
  }

  sync();
})();
