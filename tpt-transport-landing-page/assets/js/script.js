/**
 * TPT Transport Landing Page JavaScript
 */

(function($) {
    'use strict';

    $(document).ready(function() {
        // Initialize contact form
        initContactForm();

        // Smooth scrolling for anchor links
        initSmoothScrolling();

        // Add animation on scroll
        initScrollAnimations();
    });

    /**
     * Initialize contact form functionality
     */
    function initContactForm() {
        const $form = $('#tpt-contact-form');
        const $submitBtn = $form.find('button[type="submit"]');
        const $response = $('#tpt-form-response');

        $form.on('submit', function(e) {
            e.preventDefault();

            // Clear previous response
            $response.removeClass('success error').hide();

            // Get form data
            const formData = {
                action: 'tpt_contact_form',
                nonce: tpt_ajax.nonce,
                name: $('#tpt-name').val().trim(),
                email: $('#tpt-email').val().trim(),
                message: $('#tpt-message').val().trim()
            };

            // Basic validation
            if (!formData.name || !formData.email || !formData.message) {
                showFormResponse('Please fill in all required fields.', 'error');
                return;
            }

            // Email validation
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRegex.test(formData.email)) {
                showFormResponse('Please enter a valid email address.', 'error');
                return;
            }

            // Show loading state
            $submitBtn.addClass('loading').prop('disabled', true);

            // Submit form via AJAX
            $.ajax({
                url: tpt_ajax.ajax_url,
                type: 'POST',
                data: formData,
                success: function(response) {
                    if (response.success) {
                        showFormResponse(response.data, 'success');
                        $form[0].reset();
                    } else {
                        showFormResponse(response.data || 'An error occurred. Please try again.', 'error');
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Contact form error:', error);
                    showFormResponse('Sorry, there was an error sending your message. Please try again.', 'error');
                },
                complete: function() {
                    $submitBtn.removeClass('loading').prop('disabled', false);
                }
            });
        });

        /**
         * Show form response message
         */
        function showFormResponse(message, type) {
            $response
                .removeClass('success error')
                .addClass(type)
                .text(message)
                .fadeIn();

            // Auto-hide success messages after 5 seconds
            if (type === 'success') {
                setTimeout(function() {
                    $response.fadeOut();
                }, 5000);
            }
        }
    }

    /**
     * Initialize smooth scrolling for anchor links
     */
    function initSmoothScrolling() {
        $('a[href^="#"]').on('click', function(e) {
            const target = $(this.getAttribute('href'));
            if (target.length) {
                e.preventDefault();
                $('html, body').animate({
                    scrollTop: target.offset().top - 80
                }, 800);
            }
        });
    }

    /**
     * Initialize scroll animations
     */
    function initScrollAnimations() {
        const observerOptions = {
            threshold: 0.1,
            rootMargin: '0px 0px -50px 0px'
        };

        const observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) {
                    $(entry.target).addClass('animate-in');
                }
            });
        }, observerOptions);

        // Observe elements for animation
        $('.tpt-feature-card, .tpt-arch-layer, .tpt-step').each(function() {
            observer.observe(this);
        });
    }

    /**
     * Utility function to debounce function calls
     */
    function debounce(func, wait, immediate) {
        let timeout;
        return function executedFunction() {
            const context = this;
            const args = arguments;
            const later = function() {
                timeout = null;
                if (!immediate) func.apply(context, args);
            };
            const callNow = immediate && !timeout;
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
            if (callNow) func.apply(context, args);
        };
    }

    /**
     * Handle window resize events
     */
    let resizeTimeout;
    $(window).on('resize', function() {
        clearTimeout(resizeTimeout);
        resizeTimeout = setTimeout(function() {
            // Handle responsive adjustments if needed
            console.log('Window resized');
        }, 250);
    });

    /**
     * Handle form input focus/blur events for better UX
     */
    $('.tpt-form-group input, .tpt-form-group textarea').on('focus', function() {
        $(this).parent().addClass('focused');
    }).on('blur', function() {
        $(this).parent().removeClass('focused');
    });

    /**
     * Add loading states to external links
     */
    $('a[target="_blank"]').on('click', function() {
        const $link = $(this);
        const originalText = $link.text();

        // Add loading indicator for external links
        if ($link.hasClass('tpt-contact-link')) {
            $link.addClass('loading');
            setTimeout(function() {
                $link.removeClass('loading');
            }, 1000);
        }
    });

})(jQuery);
