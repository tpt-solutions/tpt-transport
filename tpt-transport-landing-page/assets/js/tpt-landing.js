/**
 * TPT Transport Landing Page JavaScript
 * Handles frontend interactions and AJAX requests
 */

(function($) {
    'use strict';

    // Initialize when document is ready
    $(document).ready(function() {
        TPTLanding.init();
    });

    // Main TPT Landing object
    window.TPTLanding = {

        // Initialize all functionality
        init: function() {
            this.bindEvents();
            this.trackPageVisit();
            this.initScrollEffects();
            this.initFormValidation();
        },

        // Bind event handlers
        bindEvents: function() {
            // Download button click
            $(document).on('click', '.tpt-download-btn', this.handleDownload.bind(this));

            // Contact form submission
            $(document).on('submit', '.tpt-contact-form', this.handleContactForm.bind(this));

            // Smooth scrolling for anchor links
            $(document).on('click', 'a[href^="#"]', this.handleSmoothScroll.bind(this));

            // Mobile menu toggle (if implemented)
            $(document).on('click', '.mobile-menu-toggle', this.toggleMobileMenu.bind(this));

            // Track button clicks for analytics
            $(document).on('click', 'a, button', this.trackClick.bind(this));
        },

        // Track page visit
        trackPageVisit: function() {
            if (typeof tptAjax === 'undefined') {
                return;
            }

            // Track page visit
            $.ajax({
                url: tptAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'tpt_track_visit',
                    nonce: tptAjax.nonce,
                    page_url: window.location.href,
                    referrer: document.referrer,
                    user_agent: navigator.userAgent
                },
                success: function(response) {
                    if (window.console && window.console.log) {
                        console.log('Page visit tracked successfully');
                    }
                },
                error: function(xhr, status, error) {
                    if (window.console && window.console.error) {
                        console.error('Failed to track page visit:', error);
                    }
                }
            });
        },

        // Handle download button click
        handleDownload: function(e) {
            e.preventDefault();

            var $button = $(e.target).closest('.tpt-download-btn');
            var $container = $button.closest('.download-button-container');
            var $progress = $container.find('.download-progress');
            var $progressFill = $progress.find('.progress-fill');
            var $progressText = $progress.find('.progress-text');

            // Disable button
            $button.prop('disabled', true).addClass('loading');

            // Show progress
            $progress.show();
            $progressText.text('Preparing download...');

            // Simulate progress animation
            var progress = 0;
            var interval = setInterval(function() {
                progress += Math.random() * 15;
                if (progress > 90) progress = 90;

                $progressFill.css('width', progress + '%');

                if (progress < 30) {
                    $progressText.text('Preparing download...');
                } else if (progress < 60) {
                    $progressText.text('Connecting to server...');
                } else {
                    $progressText.text('Starting download...');
                }
            }, 200);

            // Track download event
            $.ajax({
                url: tptAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'tpt_track_download',
                    nonce: tptAjax.nonce,
                    download_type: 'software',
                    page_url: window.location.href
                },
                success: function(response) {
                    if (window.console && window.console.log) {
                        console.log('Download tracked successfully');
                    }
                },
                error: function(xhr, status, error) {
                    if (window.console && window.console.error) {
                        console.error('Failed to track download:', error);
                    }
                }
            });

            // Start download after animation
            setTimeout(function() {
                clearInterval(interval);
                $progressFill.css('width', '100%');
                $progressText.text('Download starting...');

                // Trigger actual download
                setTimeout(function() {
                    // Get download URL from button data or fallback
                    var downloadUrl = $button.data('download-url') ||
                                    'https://github.com/PhillipC05/tpt-transport/archive/main.zip';

                    // Create temporary link and trigger download
                    var link = document.createElement('a');
                    link.href = downloadUrl;
                    link.download = 'tpt-transport.zip';
                    link.target = '_blank';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);

                    // Reset button state
                    $button.prop('disabled', false).removeClass('loading');
                    $progress.hide();
                    $progressFill.css('width', '0%');

                    // Show success message
                    TPTLanding.showNotification('Download started successfully!', 'success');

                }, 500);
            }, 2000);
        },

        // Handle contact form submission
        handleContactForm: function(e) {
            e.preventDefault();

            var $form = $(e.target);
            var $submitBtn = $form.find('.tpt-submit-btn');
            var $status = $form.find('.form-status');
            var formData = new FormData($form[0]);

            // Disable submit button
            $submitBtn.prop('disabled', true).text('Sending...');

            // Clear previous messages
            $status.removeClass('success error').hide();

            // Add AJAX action and nonce
            formData.append('action', 'tpt_contact_form');
            formData.append('nonce', tptAjax.nonce);

            // Send form data
            $.ajax({
                url: tptAjax.ajaxurl,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: function(response) {
                    if (response.success) {
                        $status.addClass('success').text(response.data.message).show();
                        $form[0].reset();

                        // Redirect to success page after delay
                        setTimeout(function() {
                            window.location.href = window.location.href + '?contact=success';
                        }, 2000);
                    } else {
                        $status.addClass('error').text(response.data.message).show();
                    }
                },
                error: function(xhr, status, error) {
                    var errorMessage = 'An error occurred. Please try again.';
                    if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                        errorMessage = xhr.responseJSON.data.message;
                    }
                    $status.addClass('error').text(errorMessage).show();
                },
                complete: function() {
                    $submitBtn.prop('disabled', false).text('Send Message');
                }
            });
        },

        // Handle smooth scrolling
        handleSmoothScroll: function(e) {
            var target = $(e.target).attr('href');

            if (target && target.startsWith('#') && target.length > 1) {
                e.preventDefault();

                var $target = $(target);
                if ($target.length) {
                    $('html, body').animate({
                        scrollTop: $target.offset().top - 100
                    }, 800, 'easeInOutCubic');
                }
            }
        },

        // Toggle mobile menu
        toggleMobileMenu: function(e) {
            e.preventDefault();
            $('.mobile-menu').toggleClass('active');
            $(e.target).toggleClass('active');
        },

        // Track button/link clicks
        trackClick: function(e) {
            var $element = $(e.target).closest('a, button');
            var elementType = $element.is('a') ? 'link' : 'button';
            var elementText = $element.text().trim() || $element.attr('title') || $element.attr('aria-label') || 'Unknown';
            var href = $element.attr('href') || '';

            // Track click event
            if (typeof gtag !== 'undefined') {
                gtag('event', 'click', {
                    event_category: elementType,
                    event_label: elementText,
                    page_location: window.location.href,
                    link_url: href
                });
            }

            // Log to console in development
            if (window.console && window.console.log) {
                console.log('Click tracked:', elementType, elementText, href);
            }
        },

        // Initialize scroll effects
        initScrollEffects: function() {
            // Add scroll class to body
            $(window).on('scroll', function() {
                var scrollTop = $(window).scrollTop();

                if (scrollTop > 100) {
                    $('body').addClass('scrolled');
                } else {
                    $('body').removeClass('scrolled');
                }

                // Animate elements on scroll
                TPTLanding.animateOnScroll();
            });

            // Trigger initial scroll check
            $(window).trigger('scroll');
        },

        // Animate elements on scroll
        animateOnScroll: function() {
            $('.feature-card, .testimonial-card, .screenshot-item').each(function() {
                var $element = $(this);
                var elementTop = $element.offset().top;
                var windowBottom = $(window).scrollTop() + $(window).height();

                if (elementTop < windowBottom - 100) {
                    $element.addClass('animate-in');
                }
            });
        },

        // Initialize form validation
        initFormValidation: function() {
            // Add real-time validation to contact form
            $('.tpt-contact-form input, .tpt-contact-form textarea').on('blur', function() {
                TPTLanding.validateField($(this));
            });

            // Add input masking for phone numbers
            $('.tpt-contact-form input[name="phone"]').on('input', function() {
                var value = $(this).val();
                // Simple phone number formatting
                value = value.replace(/[^\d]/g, '');
                if (value.length >= 6) {
                    value = value.replace(/(\d{3})(\d{3})(\d{4})/, '$1-$2-$3');
                }
                $(this).val(value);
            });
        },

        // Validate individual field
        validateField: function($field) {
            var fieldName = $field.attr('name');
            var fieldValue = $field.val();
            var $errorElement = $field.siblings('.field-error');

            // Remove previous error
            $errorElement.remove();

            // Basic validation
            var isValid = true;
            var errorMessage = '';

            switch (fieldName) {
                case 'name':
                    if (!fieldValue || fieldValue.length < 2) {
                        isValid = false;
                        errorMessage = 'Please enter your full name.';
                    }
                    break;

                case 'email':
                    var emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                    if (!fieldValue || !emailRegex.test(fieldValue)) {
                        isValid = false;
                        errorMessage = 'Please enter a valid email address.';
                    }
                    break;

                case 'message':
                    if (!fieldValue || fieldValue.length < 10) {
                        isValid = false;
                        errorMessage = 'Please enter a message with at least 10 characters.';
                    }
                    break;
            }

            // Show error if invalid
            if (!isValid) {
                $field.addClass('error').after('<span class="field-error">' + errorMessage + '</span>');
            } else {
                $field.removeClass('error');
            }

            return isValid;
        },

        // Show notification
        showNotification: function(message, type) {
            // Remove existing notifications
            $('.tpt-notification').remove();

            // Create notification element
            var $notification = $('<div class="tpt-notification ' + type + '">' +
                '<span class="notification-message">' + message + '</span>' +
                '<button class="notification-close">&times;</button>' +
                '</div>');

            // Add to page
            $('body').append($notification);

            // Show notification
            setTimeout(function() {
                $notification.addClass('show');
            }, 100);

            // Auto hide after 5 seconds
            setTimeout(function() {
                $notification.removeClass('show');
                setTimeout(function() {
                    $notification.remove();
                }, 300);
            }, 5000);

            // Close button
            $notification.find('.notification-close').on('click', function() {
                $notification.removeClass('show');
                setTimeout(function() {
                    $notification.remove();
                }, 300);
            });
        },

        // Utility functions
        debounce: function(func, wait) {
            var timeout;
            return function executedFunction() {
                var context = this;
                var args = arguments;
                var later = function() {
                    clearTimeout(timeout);
                    func.apply(context, args);
                };
                clearTimeout(timeout);
                timeout = setTimeout(later, wait);
            };
        },

        // Check if element is in viewport
        isInViewport: function(element) {
            var elementTop = $(element).offset().top;
            var elementBottom = elementTop + $(element).outerHeight();
            var viewportTop = $(window).scrollTop();
            var viewportBottom = viewportTop + $(window).height();

            return elementBottom > viewportTop && elementTop < viewportBottom;
        },

        // Get device type
        getDeviceType: function() {
            var width = $(window).width();
            if (width < 768) {
                return 'mobile';
            } else if (width < 1024) {
                return 'tablet';
            } else {
                return 'desktop';
            }
        },

        // Lazy load images
        lazyLoadImages: function() {
            $('img[data-src]').each(function() {
                var $img = $(this);
                if (TPTLanding.isInViewport($img)) {
                    $img.attr('src', $img.data('src')).removeAttr('data-src');
                }
            });
        }
    };

    // Add CSS for notifications
    var notificationStyles = `
        .tpt-notification {
            position: fixed;
            top: 20px;
            right: 20px;
            background: #333;
            color: white;
            padding: 15px 20px;
            border-radius: 6px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            z-index: 10000;
            transform: translateX(100%);
            transition: transform 0.3s ease;
            max-width: 400px;
        }

        .tpt-notification.show {
            transform: translateX(0);
        }

        .tpt-notification.success {
            background: #48bb78;
        }

        .tpt-notification.error {
            background: #e53e3e;
        }

        .tpt-notification .notification-close {
            background: none;
            border: none;
            color: white;
            font-size: 20px;
            cursor: pointer;
            margin-left: 10px;
            opacity: 0.8;
        }

        .tpt-notification .notification-close:hover {
            opacity: 1;
        }

        .tpt-notification .notification-message {
            display: inline-block;
            vertical-align: middle;
        }

        /* Loading state for buttons */
        .tpt-download-btn.loading {
            position: relative;
            color: transparent;
        }

        .tpt-download-btn.loading::after {
            content: '';
            position: absolute;
            width: 20px;
            height: 20px;
            top: 50%;
            left: 50%;
            margin-left: -10px;
            margin-top: -10px;
            border: 2px solid rgba(255,255,255,0.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        /* Error state for form fields */
        .tpt-contact-form input.error,
        .tpt-contact-form textarea.error {
            border-color: #e53e3e;
            box-shadow: 0 0 0 3px rgba(229, 62, 62, 0.1);
        }

        /* Scroll effects */
        .feature-card,
        .testimonial-card,
        .screenshot-item {
            opacity: 0;
            transform: translateY(30px);
            transition: opacity 0.6s ease, transform 0.6s ease;
        }

        .feature-card.animate-in,
        .testimonial-card.animate-in,
        .screenshot-item.animate-in {
            opacity: 1;
            transform: translateY(0);
        }
    `;

    // Add styles to head
    $('head').append('<style>' + notificationStyles + '</style>');

})(jQuery);
