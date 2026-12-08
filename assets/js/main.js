/* ------------------------------------------------------------------
   Digital Tuition Payment and QR Exam Permit System
   Minimal shared JavaScript for Task 1
   ------------------------------------------------------------------ */

document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var yearElement = document.getElementById('current-year');

    if (yearElement) {
        yearElement.textContent = new Date().getFullYear();
    }
});
