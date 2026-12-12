// 身份認證：「拍照」和「從相簿選照片」兩個框（熊叔叔 12/12 TG：來不及拍照可以上傳，但要符合規格）
// 選了一邊就清掉另一邊、框裡的字換成「已選」、下面顯示預覽；格式／大小／像素不符合當場說（送出後伺服器還會再檢查一次）
(function () {
    var MAX = 5 * 1024 * 1024, MIN_SIDE = 300, TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    function label(input) { return document.querySelector('label[for="' + input.id + '"] .camera-text'); }
    function reset(input) {
        var t = label(input);
        if (t) { t.textContent = input.id.slice(-6) === 'camera' ? '拍照' : '來不及拍照？改從相簿選一張'; }
    }
    Array.prototype.forEach.call(document.querySelectorAll('.verify-input'), function (input) {
        input.addEventListener('change', function () {
            var form = input.form, pair = document.getElementById(input.dataset.pair);
            var box = form.querySelector('.verify-preview'), img = box.querySelector('img'), msg = box.querySelector('.verify-preview-msg');
            var f = input.files && input.files[0];
            if (!f) { reset(input); box.hidden = true; return; }
            if (pair && pair.value) { pair.value = ''; reset(pair); }
            var t = label(input);
            if (t) { t.textContent = '已選：' + f.name + (input.id.slice(-6) === 'camera' ? '（按這裡重拍）' : '（按這裡重選）'); }
            var bad = [];
            if (TYPES.indexOf(f.type) < 0) { bad.push('格式要 JPG、PNG 或 WebP（iPhone 可到「設定 › 相機 › 格式」選「最相容」）'); }
            if (f.size > MAX) { bad.push('照片太大了，要 5MB 以內'); }
            box.hidden = false;
            msg.textContent = bad.length ? '這張不行：' + bad.join('；') + '，請重選一張。' : '';
            if (img.src) { URL.revokeObjectURL(img.src); }
            img.hidden = TYPES.indexOf(f.type) < 0;
            if (img.hidden) { return; }
            img.onload = function () {
                if (img.naturalWidth < MIN_SIDE || img.naturalHeight < MIN_SIDE) {
                    msg.textContent = '這張不行：照片太小了，寬和高至少要 300 像素，請重選一張。';
                }
            };
            img.src = URL.createObjectURL(f);
        });
    });
})();
