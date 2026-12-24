(function () {
    'use strict';

    var canvas = document.getElementById('live-ecg-canvas');
    if (!canvas || !canvas.getContext) {
        return;
    }

    var ctx = canvas.getContext('2d');
    var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    var width = 0;
    var height = 0;
    var dpr = 1;

    var particles = [];
    var PARTICLE_COUNT = 22;

    function createParticle(randomY) {
        var isHeart = Math.random() < 0.45;
        return {
            x: Math.random() * (width || 1280),
            y: randomY ? Math.random() * (height || 720) : (height || 720) + 30 + Math.random() * 80,
            size: isHeart ? (10 + Math.random() * 14) : (3 + Math.random() * 7),
            speedY: 14 + Math.random() * 24,
            driftAmp: 12 + Math.random() * 26,
            driftFreq: 0.4 + Math.random() * 0.8,
            phase: Math.random() * Math.PI * 2,
            alpha: isHeart ? (0.14 + Math.random() * 0.16) : (0.10 + Math.random() * 0.18),
            isHeart: isHeart
        };
    }

    function resize() {
        dpr = Math.min(window.devicePixelRatio || 1, 2);
        width = window.innerWidth || document.documentElement.clientWidth || 1280;
        height = window.innerHeight || document.documentElement.clientHeight || 720;
        canvas.width = Math.floor(width * dpr);
        canvas.height = Math.floor(height * dpr);
        canvas.style.width = width + 'px';
        canvas.style.height = height + 'px';
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

        if (particles.length === 0) {
            for (var i = 0; i < PARTICLE_COUNT; i++) {
                particles.push(createParticle(true));
            }
        }
    }

    // Realistic P-Q-R-S-T cardiac waveform returning [-0.45 .. +1.0]
    function ecgWave(phase) {
        var p = phase - Math.floor(phase);
        if (p >= 0.16 && p < 0.26) {
            var tP = (p - 0.16) / 0.10;
            return 0.14 * Math.sin(tP * Math.PI);
        }
        if (p >= 0.34 && p < 0.37) {
            return -0.22 * ((p - 0.34) / 0.03);
        }
        if (p >= 0.37 && p < 0.41) {
            return -0.22 + 1.22 * ((p - 0.37) / 0.04);
        }
        if (p >= 0.41 && p < 0.46) {
            return 1.0 - 1.45 * ((p - 0.41) / 0.05);
        }
        if (p >= 0.46 && p < 0.50) {
            return -0.45 * (1 - (p - 0.46) / 0.04);
        }
        if (p >= 0.58 && p < 0.72) {
            var tT = (p - 0.58) / 0.14;
            return 0.24 * Math.sin(tT * Math.PI);
        }
        return 0;
    }

    function drawHeart(cx, cy, size, alpha) {
        ctx.save();
        ctx.translate(cx, cy);
        var s = size / 16;
        ctx.scale(s, s);
        ctx.beginPath();
        ctx.moveTo(0, 5);
        ctx.bezierCurveTo(0, -3, -12, -5, -12, 3);
        ctx.bezierCurveTo(-12, 9, -4, 13, 0, 17);
        ctx.bezierCurveTo(4, 13, 12, 9, 12, 3);
        ctx.bezierCurveTo(12, -5, 0, -3, 0, 5);
        ctx.closePath();
        ctx.fillStyle = 'rgba(255, 214, 214, ' + alpha.toFixed(3) + ')';
        ctx.fill();
        ctx.restore();
    }

    function drawEcgLane(baselineY, amplitude, cyclePx, headX, trailLen, baseAlpha, sweepAlpha, lineWidth) {
        var step = 4;

        // Subtle continuous baseline waveform
        ctx.beginPath();
        for (var x = 0; x <= width; x += step) {
            var y = baselineY - ecgWave(x / cyclePx) * amplitude;
            if (x === 0) {
                ctx.moveTo(x, y);
            } else {
                ctx.lineTo(x, y);
            }
        }
        ctx.strokeStyle = 'rgba(255, 215, 215, ' + baseAlpha + ')';
        ctx.lineWidth = lineWidth * 0.75;
        ctx.lineJoin = 'round';
        ctx.lineCap = 'round';
        ctx.stroke();

        // Bright sweeping phosphor trail + moving pulse head
        var startX = Math.max(0, headX - trailLen);
        var endX = Math.min(width, headX);
        if (endX <= startX) {
            return;
        }

        var grad = ctx.createLinearGradient(startX, 0, endX, 0);
        grad.addColorStop(0, 'rgba(255, 225, 225, 0)');
        grad.addColorStop(0.65, 'rgba(255, 225, 225, ' + (sweepAlpha * 0.55) + ')');
        grad.addColorStop(1, 'rgba(255, 255, 255, ' + sweepAlpha + ')');

        ctx.save();
        ctx.beginPath();
        for (var sx = startX; sx <= endX; sx += 3) {
            var sy = baselineY - ecgWave(sx / cyclePx) * amplitude;
            if (sx === startX) {
                ctx.moveTo(sx, sy);
            } else {
                ctx.lineTo(sx, sy);
            }
        }
        var headY = baselineY - ecgWave(endX / cyclePx) * amplitude;
        ctx.lineTo(endX, headY);
        ctx.strokeStyle = grad;
        ctx.lineWidth = lineWidth;
        ctx.shadowColor = 'rgba(255, 190, 190, 0.85)';
        ctx.shadowBlur = 10;
        ctx.stroke();

        if (headX <= width) {
            ctx.beginPath();
            ctx.arc(endX, headY, lineWidth * 1.9, 0, Math.PI * 2);
            ctx.fillStyle = 'rgba(255, 255, 255, ' + sweepAlpha + ')';
            ctx.shadowColor = 'rgba(255, 220, 220, 0.95)';
            ctx.shadowBlur = 16;
            ctx.fill();
        }
        ctx.restore();
    }

    var lastTime = null;
    var elapsed = 0;

    function render(now) {
        if (lastTime === null) {
            lastTime = now;
        }
        var dt = Math.min((now - lastTime) / 1000, 0.05);
        lastTime = now;
        if (!reducedMotion) {
            elapsed += dt;
        }

        ctx.clearRect(0, 0, width, height);

        // Floating hearts and bokeh dots
        for (var i = 0; i < particles.length; i++) {
            var pt = particles[i];
            if (!reducedMotion) {
                pt.y -= pt.speedY * dt;
                if (pt.y < -40) {
                    particles[i] = createParticle(false);
                    pt = particles[i];
                }
            }
            var xPos = pt.x + Math.sin(elapsed * pt.driftFreq + pt.phase) * pt.driftAmp;
            if (pt.isHeart) {
                var beat = 1 + 0.14 * Math.max(0, Math.sin(elapsed * 4.2 + pt.phase));
                drawHeart(xPos, pt.y, pt.size * beat, pt.alpha);
            } else {
                ctx.beginPath();
                ctx.arc(xPos, pt.y, pt.size, 0, Math.PI * 2);
                ctx.fillStyle = 'rgba(255, 200, 200, ' + pt.alpha.toFixed(3) + ')';
                ctx.fill();
            }
        }

        // Primary & secondary moving ECG beep lines
        var cycle1 = 260;
        var trail1 = Math.min(420, Math.max(220, width * 0.34));
        var head1 = reducedMotion ? width * 0.55 : ((elapsed * 145) % (width + trail1));
        drawEcgLane(height * 0.30, 56, cycle1, head1, trail1, 0.13, 0.72, 2.4);

        var cycle2 = 220;
        var trail2 = Math.min(340, Math.max(180, width * 0.28));
        var head2 = reducedMotion ? width * 0.30 : (((elapsed * 110) + width * 0.5) % (width + trail2));
        drawEcgLane(height * 0.78, 40, cycle2, head2, trail2, 0.09, 0.46, 1.8);

        if (!reducedMotion) {
            window.requestAnimationFrame(render);
        }
    }

    resize();
    window.addEventListener('resize', resize, { passive: true });
    window.requestAnimationFrame(render);
})();
