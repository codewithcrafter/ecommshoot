document.addEventListener('DOMContentLoaded', function () {
    const reveals = document.querySelectorAll('.studio-reveal, .reveal-on-scroll');
    const observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry, idx) {
            if (entry.isIntersecting) {
                setTimeout(function () {
                    entry.target.classList.add('is-visible');
                    entry.target.classList.add('is-revealed');
                }, (idx % 4) * 75);
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.1 });

    reveals.forEach(function (el) { observer.observe(el); });
});
