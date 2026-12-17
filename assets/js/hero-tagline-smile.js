/**
 * Purple Festival Gujarat 2027 — Hero Split Underline-to-Smile Micro-Animation
 *
 * Timeline (3.6s total, plays once per homepage visit after preloader dismissal):
 *   0.00–0.30s : Smooth tagline reveal (letters stay completely stationary)
 *   0.30–1.40s : Two independent rounded purple underline strokes expand outward
 *                from near center with a clear central negative-space gap
 *   1.40–1.60s : Brief hold
 *   1.60–2.90s : Independent outward retraction (left vanishes at extreme left;
 *                right retracts to a small retained segment at extreme right)
 *   2.90–3.60s : Retained right stroke physically glides, rotates, and curves
 *                into ")" while two vertical dots reveal beside it to form ":)"
 *   3.60s+     : Static final state ("Celebrating Ability, Building an Inclusive Gujarat :)")
 */
(function () {
  "use strict";

  var SVG_NS = "http://www.w3.org/2000/svg";

  function isReducedMotionActive() {
    var osReduced = false;
    try {
      osReduced = Boolean(
        window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches
      );
    } catch (e) {
      osReduced = false;
    }
    var docEl = document.documentElement;
    var attrReduced =
      docEl.getAttribute("data-reduced-motion") === "true" ||
      docEl.classList.contains("reduced-motion");
    var a11yReduced = Boolean(
      window.PFG27_A11Y &&
        typeof window.PFG27_A11Y.getPrefs === "function" &&
        window.PFG27_A11Y.getPrefs().reducedMotion
    );
    return osReduced || attrReduced || a11yReduced;
  }

  function easeOutCubic(t) {
    var x = 1 - Math.max(0, Math.min(1, t));
    return 1 - x * x * x;
  }

  function easeInOutCubic(t) {
    var x = Math.max(0, Math.min(1, t));
    return x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2;
  }

  function easeInOutQuart(t) {
    var x = Math.max(0, Math.min(1, t));
    return x < 0.5 ? 8 * x * x * x * x : 1 - Math.pow(-2 * x + 2, 4) / 2;
  }

  function clamp01(v) {
    return v < 0 ? 0 : v > 1 ? 1 : v;
  }

  function lerp(a, b, t) {
    return a + (b - a) * t;
  }

  function fmt(n) {
    return (Math.round(n * 100) / 100).toFixed(2);
  }

  function isPreloaderVisible() {
    var preloader = document.getElementById("pfg-preloader");
    if (!preloader) return false;
    if (preloader.classList.contains("hidden")) return false;
    if (preloader.getAttribute("aria-hidden") === "true") return false;
    return true;
  }

  function initHeroTaglineAnimation() {
    var tagline = document.getElementById("pfg-hero-tagline");
    if (!tagline || tagline.getAttribute("data-smile-bound") === "1") return;
    tagline.setAttribute("data-smile-bound", "1");

    var textEl = tagline.querySelector(".pfg-hero-tagline__text");
    var slotEl = tagline.querySelector(".pfg-hero-tagline__smile-slot");
    var stageSvg = tagline.querySelector(".pfg-hero-tagline__stage");

    if (!textEl || !slotEl || !stageSvg) {
      tagline.setAttribute("data-anim-state", "done");
      return;
    }

    var started = false;
    var finished = false;
    var rafId = 0;

    function settleStatic(stateName) {
      if (rafId) {
        window.cancelAnimationFrame(rafId);
        rafId = 0;
      }
      finished = true;
      started = true;
      tagline.setAttribute("data-anim-state", stateName || "done");
      document.documentElement.classList.remove("pfg-tagline-anim-armed");
      while (stageSvg.firstChild) {
        stageSvg.removeChild(stageSvg.firstChild);
      }
    }

    if (isReducedMotionActive() || typeof window.requestAnimationFrame !== "function") {
      settleStatic("reduced");
      return;
    }

    // Arm initial hidden reveal state only while waiting to play
    tagline.setAttribute("data-anim-state", "waiting");
    document.documentElement.classList.add("pfg-tagline-anim-armed");

    function startAnimation() {
      if (started || finished) return;
      if (isReducedMotionActive()) {
        settleStatic("reduced");
        return;
      }
      started = true;
      tagline.setAttribute("data-anim-state", "running");

      // Measure geometry cleanly after layout stabilizes (supports EN/HI/GU & wrapped mobile text)
      var boxRect = tagline.getBoundingClientRect();
      var textRect = textEl.getBoundingClientRect();
      var slotRect = slotEl.getBoundingClientRect();

      if (boxRect.width < 40 || slotRect.width < 4) {
        settleStatic("done");
        return;
      }

      var boxW = boxRect.width;
      var boxH = boxRect.height;
      stageSvg.setAttribute("viewBox", "0 0 " + fmt(boxW) + " " + fmt(boxH));

      // Compute tagline horizontal underline bounds & bottom Y
      var leftEdge = Math.max(2, textRect.left - boxRect.left);
      var rightEdge = Math.min(boxW - 2, Math.max(textRect.right, slotRect.right) - boxRect.left);
      var spanW = Math.max(40, rightEdge - leftEdge);
      var midX = leftEdge + spanW * 0.5;

      // Clear central negative-space gap so the two strokes NEVER touch or merge
      var halfGap = Math.max(13, Math.min(22, spanW * 0.038));
      var leftOriginX = midX - halfGap;
      var rightOriginX = midX + halfGap;

      // Underline vertical position directly below the tagline text
      var uY = Math.min(boxH - 3, textRect.bottom - boxRect.top + 7);

      // Final ":)" coordinates inside the reserved .pfg-hero-tagline__smile-slot
      var slotLeft = slotRect.left - boxRect.left;
      var slotTop = slotRect.top - boxRect.top;
      var slotW = slotRect.width;
      var slotH = slotRect.height;

      // Stroke thickness scaled proportionally to tagline font size (sleek & crisp)
      var computedFs = parseFloat(window.getComputedStyle(tagline).fontSize) || 22;
      var strokeW = Math.max(2.1, Math.min(3.0, computedFs * 0.115));

      // Final ")" curve geometry matching the static SVG inside .pfg-hero-tagline__smile-slot
      // Static SVG viewBox is "0 0 26 24":
      //   dots at cx=6.8, cy=8.2 & 15.8, r=1.85
      //   arc  M 14.4 4.8 Q 20.8 12 14.4 19.2
      var sx = slotW / 26;
      var sy = slotH / 24;
      var endTopX = slotLeft + 14.4 * sx;
      var endTopY = slotTop + 4.8 * sy;
      var endBotX = slotLeft + 14.4 * sx;
      var endBotY = slotTop + 19.2 * sy;
      var endCtrlX = slotLeft + 20.8 * sx;
      var endCtrlY = slotTop + 12.0 * sy;

      var endCenterX = (endTopX + endBotX) * 0.5;
      var endCenterY = (endTopY + endBotY) * 0.5;
      var endHalfSpan = (endBotY - endTopY) * 0.5; // half vertical height of ")"
      var endBulge = endCtrlX - endCenterX; // positive rightward curve bulge

      // Retained right-hand tip length matches the ")" chord height for seamless physical conservation
      var tipLen = Math.min(spanW * 0.14, Math.max(14, endHalfSpan * 2.15));
      var tipRightX = rightEdge;
      var tipLeftX = Math.max(rightOriginX + 4, tipRightX - tipLen);
      var tipCenterX = (tipLeftX + tipRightX) * 0.5;
      var tipHalfSpan = (tipRightX - tipLeftX) * 0.5;

      // Two vertical dots of ":)"
      var dotX = slotLeft + 6.8 * sx;
      var dotTopY = slotTop + 8.2 * sy;
      var dotBotY = slotTop + 15.8 * sy;
      var dotR = Math.max(1.35, 1.85 * Math.min(sx, sy));

      // Create SVG primitives
      while (stageSvg.firstChild) {
        stageSvg.removeChild(stageSvg.firstChild);
      }

      var leftPath = document.createElementNS(SVG_NS, "path");
      leftPath.setAttribute("fill", "none");
      leftPath.setAttribute("stroke", "currentColor");
      leftPath.setAttribute("stroke-width", fmt(strokeW));
      leftPath.setAttribute("stroke-linecap", "round");
      leftPath.setAttribute("stroke-linejoin", "round");
      leftPath.setAttribute("opacity", "0");

      var rightPath = document.createElementNS(SVG_NS, "path");
      rightPath.setAttribute("fill", "none");
      rightPath.setAttribute("stroke", "currentColor");
      rightPath.setAttribute("stroke-width", fmt(strokeW));
      rightPath.setAttribute("stroke-linecap", "round");
      rightPath.setAttribute("stroke-linejoin", "round");
      rightPath.setAttribute("opacity", "0");

      var dotTop = document.createElementNS(SVG_NS, "circle");
      dotTop.setAttribute("cx", fmt(dotX));
      dotTop.setAttribute("cy", fmt(dotTopY));
      dotTop.setAttribute("r", "0");
      dotTop.setAttribute("fill", "currentColor");
      dotTop.setAttribute("opacity", "0");

      var dotBot = document.createElementNS(SVG_NS, "circle");
      dotBot.setAttribute("cx", fmt(dotX));
      dotBot.setAttribute("cy", fmt(dotBotY));
      dotBot.setAttribute("r", "0");
      dotBot.setAttribute("fill", "currentColor");
      dotBot.setAttribute("opacity", "0");

      stageSvg.appendChild(leftPath);
      stageSvg.appendChild(rightPath);
      stageSvg.appendChild(dotTop);
      stageSvg.appendChild(dotBot);

      // Phase 1 (0.00–0.30s): Smooth tagline text opacity reveal (stationary letters)
      textEl.style.opacity = "0";
      // Force frame boundary so CSS transition triggers cleanly
      void textEl.offsetHeight;
      textEl.style.opacity = "1";

      var t0 = performance.now();

      function tick(now) {
        if (finished) return;
        if (isReducedMotionActive()) {
          textEl.style.opacity = "";
          settleStatic("reduced");
          return;
        }

        var sec = (now - t0) / 1000;

        if (sec < 0.3) {
          // Phase 1: Tagline revealing; underlines not yet drawn
          leftPath.setAttribute("opacity", "0");
          rightPath.setAttribute("opacity", "0");
        } else if (sec < 1.4) {
          // Phase 2 (0.30–1.40s): Bidirectional outward expansion from near center
          var p2 = easeOutCubic(clamp01((sec - 0.3) / 1.1));
          var lxEnd = lerp(leftOriginX, leftEdge, p2);
          var rxEnd = lerp(rightOriginX, rightEdge, p2);
          var op2 = clamp01((sec - 0.3) / 0.14);

          leftPath.setAttribute("opacity", fmt(op2));
          rightPath.setAttribute("opacity", fmt(op2));
          leftPath.setAttribute(
            "d",
            "M " + fmt(leftOriginX) + " " + fmt(uY) + " L " + fmt(lxEnd) + " " + fmt(uY)
          );
          rightPath.setAttribute(
            "d",
            "M " + fmt(rightOriginX) + " " + fmt(uY) + " L " + fmt(rxEnd) + " " + fmt(uY)
          );
        } else if (sec < 1.6) {
          // Brief Hold (1.40–1.60s)
          leftPath.setAttribute("opacity", "1");
          rightPath.setAttribute("opacity", "1");
          leftPath.setAttribute(
            "d",
            "M " + fmt(leftOriginX) + " " + fmt(uY) + " L " + fmt(leftEdge) + " " + fmt(uY)
          );
          rightPath.setAttribute(
            "d",
            "M " + fmt(rightOriginX) + " " + fmt(uY) + " L " + fmt(rightEdge) + " " + fmt(uY)
          );
        } else if (sec < 2.9) {
          // Phase 3 (1.60–2.90s): Independent outward retraction from inner edges
          var p3 = easeInOutCubic(clamp01((sec - 1.6) / 1.3));
          var leftInnerX = lerp(leftOriginX, leftEdge, p3);
          var rightInnerX = lerp(rightOriginX, tipLeftX, p3);

          // Left stroke retracts completely to extreme left and fades cleanly
          var leftFade = p3 > 0.8 ? 1 - clamp01((p3 - 0.8) / 0.2) : 1;
          leftPath.setAttribute("opacity", fmt(leftFade));
          leftPath.setAttribute(
            "d",
            "M " + fmt(leftInnerX) + " " + fmt(uY) + " L " + fmt(leftEdge) + " " + fmt(uY)
          );

          // Right stroke retracts toward extreme right, retaining a sleek small segment
          rightPath.setAttribute("opacity", "1");
          rightPath.setAttribute(
            "d",
            "M " + fmt(rightInnerX) + " " + fmt(uY) + " L " + fmt(tipRightX) + " " + fmt(uY)
          );
        } else if (sec < 3.6) {
          // Phase 4 (2.90–3.60s): Retained right stroke bends, lifts, and rotates into ")"
          // while two vertical dots reveal beside it to form ":)"
          leftPath.setAttribute("opacity", "0");
          rightPath.setAttribute("opacity", "1");

          var u = clamp01((sec - 2.9) / 0.7);
          var e = easeInOutQuart(u);

          // Subtle arc trajectory as the stroke lifts from underline to after "Gujarat"
          var cx = lerp(tipCenterX, endCenterX, e) + Math.sin(e * Math.PI) * 5;
          var cy = lerp(uY, endCenterY, e);
          var halfL = lerp(tipHalfSpan, endHalfSpan, e);
          // Rotate from 0 rad (horizontal) -> +PI/2 rad (vertical) so left tip becomes top of ")"
          var angle = lerp(0, Math.PI * 0.5, e);
          var cosA = Math.cos(angle);
          var sinA = Math.sin(angle);

          // Endpoints along rotated chord
          var x0 = cx - halfL * cosA;
          var y0 = cy - halfL * sinA;
          var x2 = cx + halfL * cosA;
          var y2 = cy + halfL * sinA;

          // Outward curve control point along rotated normal (0, -1) -> (+1, 0) at 90deg
          // Quadratic Bezier midpoint passes through (M + ctrl)/2, so offset = endBulge
          var bulge = lerp(0, endBulge, easeInOutCubic(clamp01((u - 0.08) / 0.92)));
          var ctrlX = cx + bulge * sinA;
          var ctrlY = cy - bulge * cosA;

          rightPath.setAttribute(
            "d",
            "M " +
              fmt(x0) +
              " " +
              fmt(y0) +
              " Q " +
              fmt(ctrlX) +
              " " +
              fmt(ctrlY) +
              " " +
              fmt(x2) +
              " " +
              fmt(y2)
          );

          // Reveal two small vertically aligned dots beside the curving ")"
          var dotP = easeOutCubic(clamp01((u - 0.36) / 0.56));
          var curR = dotR * lerp(0.35, 1, dotP);
          dotTop.setAttribute("r", fmt(curR));
          dotTop.setAttribute("opacity", fmt(dotP));
          dotBot.setAttribute("r", fmt(curR));
          dotBot.setAttribute("opacity", fmt(dotP));
        } else {
          // 3.60s+: Static final state — hand off cleanly to inline static ":)" SVG
          textEl.style.opacity = "";
          settleStatic("done");
          return;
        }

        rafId = window.requestAnimationFrame(tick);
      }

      rafId = window.requestAnimationFrame(tick);
    }

    function maybeStart() {
      if (started || finished) return;
      if (isReducedMotionActive()) {
        settleStatic("reduced");
        return;
      }
      if (!isPreloaderVisible()) {
        // Small micro-frame delay lets header/curtain paint cleanly before reveal starts
        window.setTimeout(startAnimation, 60);
      }
    }

    // Listen for preloader dismissal/completion
    window.addEventListener("pfg27:preloader-finished", function () {
      maybeStart();
    });

    // Observe #pfg-preloader class changes so we fire immediately once curtain hides
    var preloaderEl = document.getElementById("pfg-preloader");
    if (preloaderEl && typeof window.MutationObserver === "function") {
      var preObs = new MutationObserver(function () {
        if (!isPreloaderVisible()) {
          preObs.disconnect();
          maybeStart();
        }
      });
      preObs.observe(preloaderEl, { attributes: true, attributeFilter: ["class", "aria-hidden"] });
    }

    // Observe language or reduced-motion live changes — settle cleanly if toggled mid-animation
    if (typeof window.MutationObserver === "function") {
      var docObs = new MutationObserver(function (muts) {
        for (var i = 0; i < muts.length; i++) {
          var attr = muts[i].attributeName;
          if (attr === "data-reduced-motion" && isReducedMotionActive()) {
            textEl.style.opacity = "";
            settleStatic("reduced");
            docObs.disconnect();
            return;
          }
          if (attr === "data-lang" && started && !finished) {
            textEl.style.opacity = "";
            settleStatic("done");
            docObs.disconnect();
            return;
          }
        }
      });
      docObs.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ["data-reduced-motion", "data-lang"],
      });
    }

    // If resize occurs mid-flight, finish cleanly to avoid misaligned overlay coordinates
    window.addEventListener("resize", function () {
      if (started && !finished) {
        textEl.style.opacity = "";
        settleStatic("done");
      }
    });

    // Trigger immediately if preloader was already skipped / already seen in session
    window.setTimeout(maybeStart, 80);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initHeroTaglineAnimation);
  } else {
    initHeroTaglineAnimation();
  }
})();
