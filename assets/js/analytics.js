/**
 * DpemailWP Analytics Dashboard JavaScript
 */

(function($) {
    'use strict';

    window.DpemailAnalyticsDashboard = {
        
        // Configuration
        config: {
            dateFormat: 'YYYY-MM-DD',
            chartColors: {
                primary: '#0073aa',
                secondary: '#00a32a', 
                warning: '#dba617',
                danger: '#d63638',
                info: '#72aee6'
            }
        },
        
        // Data storage
        data: {},
        charts: {},
        
        /**
         * Initialize dashboard
         */
        init: function(initialData) {
            this.data = initialData || {};
            this.setupDateRangePicker();
            this.setupEventHandlers();
            this.initializeCharts();
            this.loadTabContent();
        },
        
        /**
         * Setup date range picker
         */
        setupDateRangePicker: function() {
            $('#daterange, #daterange-campaigns').daterangepicker({
                startDate: moment().subtract(29, 'days'),
                endDate: moment(),
                ranges: {
                    'Today': [moment(), moment()],
                    'Yesterday': [moment().subtract(1, 'days'), moment().subtract(1, 'days')],
                    'Last 7 Days': [moment().subtract(6, 'days'), moment()],
                    'Last 30 Days': [moment().subtract(29, 'days'), moment()],
                    'This Month': [moment().startOf('month'), moment().endOf('month')],
                    'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]
                },
                locale: {
                    format: 'MM/DD/YYYY'
                }
            });
        },
        
        /**
         * Setup event handlers
         */
        setupEventHandlers: function() {
            var self = this;
            
            // Refresh data button
            $('#refresh-data').on('click', function() {
                self.refreshDashboardData();
            });
            
            // Export data button
            $('#export-data').on('click', function() {
                self.showExportModal();
            });
            
            // Tab switching
            $('.tab-button').on('click', function() {
                var tabId = $(this).data('tab');
                self.switchTab(tabId);
            });
            
            // Date range change
            $('#daterange').on('apply.daterangepicker', function(ev, picker) {
                self.refreshDashboardData(picker.startDate.format('YYYY-MM-DD'), picker.endDate.format('YYYY-MM-DD'));
            });
            
            // Campaign filter
            $('#filter-campaigns').on('click', function() {
                self.filterCampaignReports();
            });
        },
        
        /**
         * Initialize charts
         */
        initializeCharts: function() {
            this.createEngagementTrendsChart();
            this.createPerformancePieChart();
        },
        
        /**
         * Create engagement trends chart
         */
        createEngagementTrendsChart: function() {
            var ctx = document.getElementById('engagement-trends-chart');
            if (!ctx) return;
            
            var trendingData = this.data.trending || {};
            var dateKeyRegex = /^\d{4}-\d{2}-\d{2}$/; // YYYY-MM-DD
            var dates = Object.keys(trendingData)
                .filter(function(k){ return dateKeyRegex.test(k); })
                .sort();
            var datasets = this.prepareTrendingDatasets(trendingData, dates);
            
            this.charts.engagementTrends = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: dates.map(function(date){ return moment(date, 'YYYY-MM-DD', true).isValid() ? moment(date, 'YYYY-MM-DD').format('MMM DD') : date; }),
                    datasets: datasets
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        title: {
                            display: true,
                            text: 'Email Engagement Trends'
                        },
                        legend: {
                            position: 'top'
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Count'
                            }
                        },
                        x: {
                            title: {
                                display: true,
                                text: 'Date'
                            }
                        }
                    },
                    interaction: {
                        intersect: false,
                        mode: 'index'
                    }
                }
            });
        },
        
        /**
         * Create performance pie chart
         */
        createPerformancePieChart: function() {
            var ctx = document.getElementById('performance-pie-chart');
            if (!ctx) return;
            
            var metrics = this.data.last_30_days?.events || {};
            var data = [
                metrics.opened?.unique_recipients || 0,
                metrics.clicked?.unique_recipients || 0,
                metrics.bounced?.unique_recipients || 0,
                metrics.unsubscribed?.unique_recipients || 0
            ];
            
            this.charts.performancePie = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: ['Opens', 'Clicks', 'Bounces', 'Unsubscribes'],
                    datasets: [{
                        data: data,
                        backgroundColor: [
                            this.config.chartColors.primary,
                            this.config.chartColors.secondary,
                            this.config.chartColors.warning,
                            this.config.chartColors.danger
                        ],
                        borderWidth: 2,
                        borderColor: '#fff'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        title: {
                            display: true,
                            text: 'Email Performance Distribution'
                        },
                        legend: {
                            position: 'bottom'
                        }
                    }
                }
            });
        },
        
        /**
         * Prepare trending datasets for line chart
         */
        prepareTrendingDatasets: function(trendingData, dates) {
            var eventTypes = ['sent', 'opened', 'clicked', 'bounced'];
            var eventColors = {
                sent:         '#8c8f94',
                opened:       '#0073aa',
                clicked:      '#00a32a',
                bounced:      '#dba617',
                unsubscribed: '#d63638'
            };
            var datasets = [];

            eventTypes.forEach((eventType) => {
                var data = dates.map(date => trendingData[date]?.[eventType] || 0);
                var color = eventColors[eventType] || '#72aee6';

                datasets.push({
                    label: eventType.charAt(0).toUpperCase() + eventType.slice(1),
                    data: data,
                    borderColor: color,
                    backgroundColor: color + '20',
                    tension: 0.4,
                    fill: false
                });
            });

            return datasets;
        },
        
        /**
         * Switch tabs
         */
        switchTab: function(tabId) {
            // Update tab buttons
            $('.tab-button').removeClass('active');
            $(`.tab-button[data-tab="${tabId}"]`).addClass('active');
            
            // Update tab content
            $('.tab-content').removeClass('active');
            $(`#${tabId}-tab`).addClass('active');
            
            // Load tab-specific content
            this.loadTabContent(tabId);
        },
        
        /**
         * Load tab content
         */
        loadTabContent: function(tabId) {
            switch(tabId) {
                case 'campaigns':
                    this.loadCampaignAnalytics();
                    break;
                case 'subscribers':
                    this.loadSubscriberAnalytics();
                    break;
                case 'performance':
                    this.loadPerformanceAnalytics();
                    break;
            }
        },
        
        /**
         * Load campaign analytics
         */
        loadCampaignAnalytics: function() {
            var self = this;
            var $container = $('#campaigns-analytics-content');
            
            $container.html('<div class="loading">Loading campaign analytics...</div>');
            
            $.post(dpemailAnalytics.ajaxUrl, {
                action: 'dpemail_get_campaign_analytics',
                _ajax_nonce: dpemailAnalytics.nonce
            }, function(response) {
                if (response.success) {
                    self.renderCampaignAnalytics(response.data, $container);
                } else {
                    $container.html('<div class="error">Failed to load campaign analytics.</div>');
                }
            });
        },
        
        /**
         * Render campaign analytics
         */
        renderCampaignAnalytics: function(data, $container) {
            var html = '<div class="campaign-analytics">';
            
            if (data.length === 0) {
                html += '<p>No campaign data available for the selected period.</p>';
            } else {
                html += '<table class="wp-list-table widefat fixed striped">';
                html += '<thead><tr>';
                html += '<th>Campaign</th><th>Sent</th><th>Opened</th><th>Clicked</th><th>Open Rate</th><th>Click Rate</th>';
                html += '</tr></thead><tbody>';
                
                data.forEach(function(campaign) {
                    html += '<tr>';
                    html += `<td>${campaign.campaign_name || 'Unnamed Campaign'}</td>`;
                    html += `<td>${parseInt(campaign.sent).toLocaleString()}</td>`;
                    html += `<td>${parseInt(campaign.opened).toLocaleString()}</td>`;
                    html += `<td>${parseInt(campaign.clicked).toLocaleString()}</td>`;
                    html += `<td>${parseFloat(campaign.open_rate).toFixed(2)}%</td>`;
                    html += `<td>${parseFloat(campaign.click_rate).toFixed(2)}%</td>`;
                    html += '</tr>';
                });
                
                html += '</tbody></table>';
            }
            
            html += '</div>';
            $container.html(html);
        },
        
        /**
         * Load subscriber analytics
         */
        loadSubscriberAnalytics: function() {
            var self = this;
            var $container = $('#subscribers-analytics-content');
            
            $container.html('<div class="loading">Loading subscriber analytics...</div>');
            
            $.post(dpemailAnalytics.ajaxUrl, {
                action: 'dpemail_get_subscriber_analytics',
                _ajax_nonce: dpemailAnalytics.nonce
            }, function(response) {
                if (response.success) {
                    self.renderSubscriberAnalytics(response.data, $container);
                } else {
                    $container.html('<div class="error">Failed to load subscriber analytics.</div>');
                }
            });
        },
        
        /**
         * Render subscriber analytics
         */
        renderSubscriberAnalytics: function(data, $container) {
            var html = '<div class="subscriber-analytics">';
            
            // Growth chart
            html += '<div class="chart-section">';
            html += '<h4>Subscriber Growth</h4>';
            html += '<div class="chart-container">';
            html += '<canvas id="subscriber-growth-chart-tab"></canvas>';
            html += '</div>';
            html += '</div>';
            
            // Engagement distribution
            html += '<div class="engagement-section">';
            html += '<h4>Engagement Distribution</h4>';
            html += '<div class="chart-container">';
            html += '<canvas id="engagement-distribution-chart-tab"></canvas>';
            html += '</div>';
            html += '</div>';
            
            html += '</div>';
            $container.html(html);
            
            // Create charts
            setTimeout(() => {
                this.createSubscriberGrowthChart(data.growth_data);
                this.createEngagementDistributionChart(data.engagement_distribution);
            }, 100);
        },
        
        /**
         * Create subscriber growth chart
         */
        createSubscriberGrowthChart: function(growthData) {
            var ctx = document.getElementById('subscriber-growth-chart-tab');
            if (!ctx || !growthData) return;
            
            var labels = growthData.map(item => moment(item.date).format('MMM DD'));
            var totalData = growthData.map(item => item.total);
            var newData = growthData.map(item => item.new_active);
            
            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Total Subscribers',
                        data: totalData,
                        borderColor: this.config.chartColors.primary,
                        backgroundColor: this.config.chartColors.primary + '20',
                        tension: 0.4
                    }, {
                        label: 'New Subscribers',
                        data: newData,
                        borderColor: this.config.chartColors.secondary,
                        backgroundColor: this.config.chartColors.secondary + '20',
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        intersect: false,
                        mode: 'index'
                    },
                    plugins: {
                        legend: {
                            display: true,
                            position: 'top'
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Subscribers'
                            },
                            grid: {
                                color: 'rgba(0, 0, 0, 0.1)'
                            }
                        },
                        x: {
                            grid: {
                                color: 'rgba(0, 0, 0, 0.1)'
                            }
                        }
                    }
                }
            });
        },
        
        /**
         * Create engagement distribution chart
         */
        createEngagementDistributionChart: function(distributionData) {
            var ctx = document.getElementById('engagement-distribution-chart-tab');
            if (!ctx || !distributionData) return;

            var colorMap = {
                'Highly Engaged':     '#00a32a',
                'Moderately Engaged': '#0073aa',
                'Low Engagement':     '#dba617',
                'Inactive':           '#8c8f94'
            };

            var labels = distributionData.map(item => item.engagement_level);
            var data   = distributionData.map(item => parseInt(item.count));
            var colors = labels.map(label => colorMap[label] || '#72aee6');

            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Subscribers',
                        data: data,
                        backgroundColor: colors
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Number of Subscribers'
                            }
                        }
                    }
                }
            });
        },
        
        /**
         * Load performance analytics
         */
        loadPerformanceAnalytics: function() {
            var $container = $('#performance-analytics-content');
            
            var html = '<div class="performance-analytics">';
            html += '<h4>Performance Insights</h4>';
            
            // Performance metrics comparison
            html += '<div class="performance-comparison">';
            html += '<div class="metric-comparison">';
            html += '<h5>Current vs Previous Period</h5>';
            html += '<div id="performance-comparison-chart-container">';
            html += '<canvas id="performance-comparison-chart" width="400" height="200"></canvas>';
            html += '</div>';
            html += '</div>';
            html += '</div>';
            
            // Recommendations
            html += '<div class="recommendations">';
            html += '<h5>Performance Recommendations</h5>';
            html += '<ul>';
            html += '<li>Monitor your open rates - aim for 20% or higher</li>';
            html += '<li>Keep click rates above 3% for optimal engagement</li>';
            html += '<li>Maintain bounce rates below 5% for good deliverability</li>';
            html += '<li>Track unsubscribe rates - keep them under 2%</li>';
            html += '</ul>';
            html += '</div>';
            
            html += '</div>';
            $container.html(html);
            
            // Create comparison chart
            setTimeout(() => {
                this.createPerformanceComparisonChart();
            }, 100);
        },
        
        /**
         * Create performance comparison chart
         */
        createPerformanceComparisonChart: function() {
            var ctx = document.getElementById('performance-comparison-chart');
            if (!ctx) return;
            
            var current = this.data.last_7_days?.rates || {};
            var previous = this.data.last_30_days?.rates || {};
            
            new Chart(ctx, {
                type: 'radar',
                data: {
                    labels: ['Open Rate', 'Click Rate', 'Bounce Rate', 'Unsubscribe Rate'],
                    datasets: [{
                        label: 'Last 7 Days',
                        data: [
                            current.open_rate || 0,
                            current.click_rate || 0,
                            current.bounce_rate || 0,
                            current.unsubscribe_rate || 0
                        ],
                        borderColor: this.config.chartColors.primary,
                        backgroundColor: this.config.chartColors.primary + '30'
                    }, {
                        label: 'Last 30 Days',
                        data: [
                            previous.open_rate || 0,
                            previous.click_rate || 0,
                            previous.bounce_rate || 0,
                            previous.unsubscribe_rate || 0
                        ],
                        borderColor: this.config.chartColors.secondary,
                        backgroundColor: this.config.chartColors.secondary + '30'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        r: {
                            beginAtZero: true,
                            max: Math.max(50, previous.open_rate || 0, current.open_rate || 0)
                        }
                    }
                }
            });
        },
        
        /**
         * Refresh dashboard data
         */
        refreshDashboardData: function(startDate, endDate) {
            var self = this;
            
            // Show loading state
            $('.metric-value').text('...');
            
            var requestData = {
                action: 'dpemail_get_dashboard_data',
                nonce: dpemailAnalytics.nonce
            };
            
            if (startDate && endDate) {
                requestData.start_date = startDate;
                requestData.end_date = endDate;
            }
            
            $.post(dpemailAnalytics.ajaxUrl, requestData, function(response) {
                if (response.success) {
                    self.data = response.data;
                    self.updateMetricCards();
                    self.updateCharts();
                    self.updateTopContent(response.data.top_content);
                }
            });
        },
        
        /**
         * Update metric cards
         */
        updateMetricCards: function() {
            var metrics = this.data.metrics || {};
            
            $('#total-sent').text(parseInt(metrics.sent || 0).toLocaleString());
            $('#open-rate').text((metrics.rates?.opened || 0) + '%');
            $('#click-rate').text((metrics.rates?.clicked || 0) + '%');
            $('#bounce-rate').text((metrics.rates?.bounced || 0) + '%');
        },
        
        /**
         * Update charts with new data
         */
        updateCharts: function() {
            // Update engagement trends chart
            if (this.charts.engagementTrends && this.data.trending) {
                var dates = Object.keys(this.data.trending).sort();
                var datasets = this.prepareTrendingDatasets(this.data.trending, dates);
                
                this.charts.engagementTrends.data.labels = dates.map(date => moment(date).format('MMM DD'));
                this.charts.engagementTrends.data.datasets = datasets;
                this.charts.engagementTrends.update();
            }
            
            // Update performance pie chart
            if (this.charts.performancePie && this.data.metrics) {
                var events = this.data.metrics.events || {};
                var newData = [
                    events.opened?.unique_recipients || 0,
                    events.clicked?.unique_recipients || 0,
                    events.bounced?.unique_recipients || 0,
                    events.unsubscribed?.unique_recipients || 0
                ];
                
                this.charts.performancePie.data.datasets[0].data = newData;
                this.charts.performancePie.update();
            }
        },
        
        /**
         * Update top content list
         */
        updateTopContent: function(topContent) {
            var $container = $('#top-content-list');
            
            if (!topContent || topContent.length === 0) {
                $container.html('<p>No content data available.</p>');
                return;
            }
            
            var html = '<div class="top-content-list">';
            topContent.forEach(function(content, index) {
                html += '<div class="content-item">';
                html += `<div class="content-rank">${index + 1}</div>`;
                html += '<div class="content-details">';
                html += `<div class="content-subject">${content.subject}</div>`;
                html += '<div class="content-metrics">';
                html += `<span class="metric">Opens: ${content.opens}</span>`;
                html += `<span class="metric">Clicks: ${content.clicks}</span>`;
                html += `<span class="metric">Rate: ${content.open_rate}%</span>`;
                html += '</div>';
                html += '</div>';
                html += '</div>';
            });
            html += '</div>';
            
            $container.html(html);
        },
        
        /**
         * Show export modal
         */
        showExportModal: function() {
            var modalHtml = `
                <div id="dpemail-export-modal" class="modal" style="display: block;">
                    <div class="modal-content">
                        <span class="close">&times;</span>
                        <h3>Export Analytics Data</h3>
                        <form id="export-form">
                            <p>
                                <label>Data Type:</label>
                                <select name="data_type">
                                    <option value="overview">Overview Metrics</option>
                                    <option value="campaigns">Campaign Data</option>
                                    <option value="subscribers">Subscriber Data</option>
                                </select>
                            </p>
                            <p>
                                <label>Format:</label>
                                <select name="format">
                                    <option value="csv">CSV</option>
                                    <option value="excel">Excel</option>
                                </select>
                            </p>
                            <p>
                                <label>Time Period (days):</label>
                                <input type="number" name="days" value="30" min="1" max="365">
                            </p>
                            <p>
                                <button type="submit" class="button button-primary">Export Data</button>
                                <button type="button" class="button" onclick="$('#dpemail-export-modal').remove()">Cancel</button>
                            </p>
                        </form>
                    </div>
                </div>
            `;
            
            $('body').append(modalHtml);
            
            // Handle export form submission
            $('#export-form').on('submit', function(e) {
                e.preventDefault();
                
                var formData = {
                    action: 'dpemail_export_analytics',
                    nonce: dpemailAnalytics.nonce,
                    data_type: $('select[name="data_type"]').val(),
                    format: $('select[name="format"]').val(),
                    days: $('input[name="days"]').val()
                };
                
                // Create download link
                var url = dpemailAnalytics.ajaxUrl + '?' + $.param(formData);
                window.open(url, '_blank');
                
                $('#dpemail-export-modal').remove();
            });
            
            // Close modal
            $('.close').on('click', function() {
                $('#dpemail-export-modal').remove();
            });
        },
        
        /**
         * Filter campaign reports
         */
        filterCampaignReports: function() {
            // Implementation for campaign filtering
            console.log('Filtering campaign reports...');
        }
    };
    
    // Campaign Reports functionality
    window.DpemailCampaignReports = {

        chart: null,

        init: function() {
            this.setupDateRangePicker();
            this.setupEventHandlers();
            this.loadAllCampaigns();
        },

        setupDateRangePicker: function() {
            if (typeof $.fn.daterangepicker === 'undefined') return;
            $('#daterange-campaigns').daterangepicker({
                startDate: moment().subtract(89, 'days'),
                endDate: moment(),
                ranges: {
                    'Last 30 Days':  [moment().subtract(29, 'days'),  moment()],
                    'Last 60 Days':  [moment().subtract(59, 'days'),  moment()],
                    'Last 90 Days':  [moment().subtract(89, 'days'),  moment()],
                    'This Year':     [moment().startOf('year'),       moment()],
                    'All Time':      [moment('2020-01-01'),           moment()]
                },
                locale: { format: 'MM/DD/YYYY' }
            });
        },

        setupEventHandlers: function() {
            var self = this;
            $('#filter-campaigns').on('click', function() { self.loadAllCampaigns(); });
            $('#campaign-filter').on('change', function() {
                var id = $(this).val();
                if (id && id !== 'all') {
                    self.loadCampaignDetail(id);
                } else {
                    self.loadAllCampaigns();
                }
            });
        },

        loadAllCampaigns: function() {
            var self = this;
            var $table = $('#campaign-comparison-table');
            $table.html('<p>Loading&hellip;</p>');

            var postData = {
                action: 'dpemail_get_campaign_analytics',
                _ajax_nonce: dpemailAnalytics.nonce
            };

            var drpEl = document.getElementById('daterange-campaigns');
            if (drpEl && $(drpEl).data('daterangepicker')) {
                var picker = $(drpEl).data('daterangepicker');
                postData.start_date = picker.startDate.format('YYYY-MM-DD');
                postData.end_date   = picker.endDate.format('YYYY-MM-DD');
            }

            $.post(dpemailAnalytics.ajaxUrl, postData, function(response) {
                if (response.success && Array.isArray(response.data)) {
                    self.renderComparisonTable(response.data, $table);
                    self.renderOverviewChart(response.data);
                    self.populateFilter(response.data);
                } else {
                    $table.html('<p class="dpemail-notice-warning">No campaign data found. Campaigns must store a <code>campaign_id</code> in their event data to appear here.</p>');
                }
            });
        },

        populateFilter: function(campaigns) {
            var $select = $('#campaign-filter');
            $select.find('option:not([value="all"])').remove();
            campaigns.forEach(function(c) {
                if (c.campaign_id) {
                    var name = c.campaign_name
                        ? c.campaign_name.replace(/^"|"$/g, '')
                        : 'Campaign ' + c.campaign_id.replace(/^"|"$/g, '');
                    $select.append('<option value="' + $('<div>').text(c.campaign_id.replace(/^"|"$/g, '')).html() + '">' + $('<div>').text(name).html() + '</option>');
                }
            });
        },

        renderComparisonTable: function(campaigns, $container) {
            if (!campaigns.length) {
                $container.html('<p>No campaigns found for the selected period.</p>');
                return;
            }
            var html = '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                '<th>Campaign</th><th>Sent</th><th>Unique Opens</th><th>Unique Clicks</th>' +
                '<th>Open Rate</th><th>Click Rate</th><th>Bounce Rate</th>' +
                '</tr></thead><tbody>';

            campaigns.forEach(function(c) {
                var name = c.campaign_name
                    ? $('<div>').text(c.campaign_name.replace(/^"|"$/g, '')).html()
                    : 'Unnamed Campaign';
                var id = c.campaign_id ? c.campaign_id.replace(/^"|"$/g, '') : '';
                html += '<tr>';
                html += '<td><a href="#" class="dpemail-view-campaign" data-id="' + id + '">' + name + '</a></td>';
                html += '<td>' + parseInt(c.sent || 0).toLocaleString() + '</td>';
                html += '<td>' + parseInt(c.opened || 0).toLocaleString() + '</td>';
                html += '<td>' + parseInt(c.clicked || 0).toLocaleString() + '</td>';
                html += '<td>' + parseFloat(c.open_rate || 0).toFixed(2) + '%</td>';
                html += '<td>' + parseFloat(c.click_rate || 0).toFixed(2) + '%</td>';
                html += '<td>' + parseFloat(c.bounce_rate || 0).toFixed(2) + '%</td>';
                html += '</tr>';
            });
            html += '</tbody></table>';
            $container.html(html);

            var self = this;
            $container.find('.dpemail-view-campaign').on('click', function(e) {
                e.preventDefault();
                self.loadCampaignDetail($(this).data('id'));
            });
        },

        renderOverviewChart: function(campaigns) {
            var ctx = document.getElementById('campaign-performance-chart');
            if (!ctx) return;
            if (this.chart) { this.chart.destroy(); }

            var top = campaigns.slice(0, 10);
            var labels     = top.map(function(c) { return c.campaign_name ? c.campaign_name.replace(/^"|"$/g, '').substring(0,30) : 'Unnamed'; });
            var openRates  = top.map(function(c) { return parseFloat(c.open_rate  || 0); });
            var clickRates = top.map(function(c) { return parseFloat(c.click_rate || 0); });

            this.chart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'Open Rate %',  data: openRates,  backgroundColor: '#0073aa' },
                        { label: 'Click Rate %', data: clickRates, backgroundColor: '#00a32a' }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        title: { display: true, text: 'Campaign Performance (Top 10)' },
                        legend: { position: 'top' }
                    },
                    scales: {
                        y: { beginAtZero: true, title: { display: true, text: 'Rate (%)' } },
                        x: { ticks: { maxRotation: 45 } }
                    }
                }
            });
        },

        loadCampaignDetail: function(campaignId) {
            var self = this;
            var $detail = $('#campaign-details-container');
            $detail.html('<p>Loading campaign detail&hellip;</p>');

            $.post(dpemailAnalytics.ajaxUrl, {
                action: 'dpemail_get_campaign_analytics',
                campaign_id: campaignId,
                _ajax_nonce: dpemailAnalytics.nonce
            }, function(response) {
                if (response.success) {
                    self.renderCampaignDetail(response.data, $detail);
                } else {
                    $detail.html('<p>Failed to load campaign detail.</p>');
                }
            });
        },

        renderCampaignDetail: function(data, $container) {
            var rates  = data.rates   || {};
            var unique = data.unique_metrics || {};
            var raw    = data.metrics || {};

            var html = '<div class="dpemail-grid dpemail-grid-4 dpemail-mb-lg">';
            var stats = [
                { label: 'Unique Open Rate',  value: (rates.open_rate   || 0) + '%', sub: (unique.opened   || 0) + ' openers' },
                { label: 'Unique Click Rate', value: (rates.click_rate  || 0) + '%', sub: (unique.clicked  || 0) + ' clickers' },
                { label: 'Bounce Rate',       value: (rates.bounce_rate || 0) + '%', sub: (unique.bounced  || 0) + ' bounced' },
                { label: 'Unsubscribe Rate',  value: (rates.unsubscribe_rate || 0) + '%', sub: (unique.unsubscribed || 0) + ' unsubscribed' }
            ];
            stats.forEach(function(s) {
                html += '<div class="dpemail-stat-card">';
                html += '<div class="dpemail-stat-value">' + s.value + '</div>';
                html += '<h3 class="dpemail-stat-label">' + s.label + '</h3>';
                html += '<div class="dpemail-stat-change">' + s.sub + '</div>';
                html += '</div>';
            });
            html += '</div>';
            $container.html(html);
        }
    };
    
    // Subscriber Analytics functionality
    window.DpemailSubscriberAnalytics = {

        charts: {},

        init: function() {
            this.loadAllData();
        },

        loadAllData: function() {
            var self = this;

            $.post(dpemailAnalytics.ajaxUrl, {
                action: 'dpemail_get_subscriber_analytics',
                _ajax_nonce: dpemailAnalytics.nonce
            }, function(response) {
                if (response.success) {
                    var d = response.data;
                    self.renderGrowthChart(d.growth_data);
                    self.renderEngagementDistribution(d.engagement_distribution);
                    self.renderSegmentPerformance(d.segment_performance);
                    self.renderLifecycleData(d.lifecycle_data);
                } else {
                    $('#segment-performance-container, #lifecycle-analysis-container')
                        .html('<p>Failed to load subscriber data.</p>');
                }
            });
        },

        renderGrowthChart: function(growthData) {
            var ctx = document.getElementById('subscriber-growth-chart');
            if (!ctx) return;
            if (!growthData || !growthData.length) {
                ctx.parentNode.innerHTML = '<p>No subscriber growth data for this period.</p>';
                return;
            }

            var labels   = growthData.map(function(r) { return moment(r.date).format('MMM DD'); });
            var newSubs  = growthData.map(function(r) { return r.new_active || 0; });
            var unsubs   = growthData.map(function(r) { return -(r.new_unsubscribed || 0); });

            if (this.charts.growth) this.charts.growth.destroy();

            this.charts.growth = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'New Subscribers', data: newSubs, backgroundColor: '#00a32a', stack: 'a' },
                        { label: 'Unsubscribes',    data: unsubs,  backgroundColor: '#d63638', stack: 'a' }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'top' },
                        tooltip: {
                            callbacks: {
                                label: function(ctx) {
                                    return ctx.dataset.label + ': ' + Math.abs(ctx.parsed.y);
                                }
                            }
                        }
                    },
                    scales: {
                        x: { stacked: true },
                        y: { stacked: true, title: { display: true, text: 'Subscribers' } }
                    }
                }
            });
        },

        renderEngagementDistribution: function(distData) {
            var ctx = document.getElementById('engagement-distribution-chart');
            if (!ctx) return;
            if (!distData || !distData.length) {
                ctx.parentNode.innerHTML = '<p>No engagement distribution data available.</p>';
                return;
            }

            var colorMap = {
                'Highly Engaged':     '#00a32a',
                'Moderately Engaged': '#0073aa',
                'Low Engagement':     '#dba617',
                'Inactive':           '#8c8f94'
            };

            var labels = distData.map(function(r) { return r.engagement_level; });
            var data   = distData.map(function(r) { return parseInt(r.count); });
            var colors = labels.map(function(l) { return colorMap[l] || '#72aee6'; });
            var total  = data.reduce(function(a, b) { return a + b; }, 0);

            if (this.charts.distribution) this.charts.distribution.destroy();

            this.charts.distribution = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{ data: data, backgroundColor: colors, borderWidth: 2, borderColor: '#fff' }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    var pct = total > 0 ? ((context.parsed / total) * 100).toFixed(1) : 0;
                                    return context.label + ': ' + context.parsed.toLocaleString() + ' (' + pct + '%)';
                                }
                            }
                        }
                    }
                }
            });
        },

        renderSegmentPerformance: function(segData) {
            var $c = $('#segment-performance-container');
            if (!segData || !segData.length) {
                $c.html('<p>No segment data available.</p>');
                return;
            }

            var html = '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                '<th>Source</th><th>Subscribers</th><th>Emails Sent</th>' +
                '<th>Unique Opens</th><th>Unique Clicks</th><th>Open Rate</th><th>Click Rate</th>' +
                '</tr></thead><tbody>';

            segData.forEach(function(seg) {
                var sent   = parseInt(seg.emails_sent || 0);
                var opens  = parseInt(seg.opens || 0);
                var clicks = parseInt(seg.clicks || 0);
                html += '<tr>';
                html += '<td>' + (seg.segment_name || 'Unknown') + '</td>';
                html += '<td>' + parseInt(seg.subscriber_count || 0).toLocaleString() + '</td>';
                html += '<td>' + sent.toLocaleString() + '</td>';
                html += '<td>' + opens.toLocaleString() + '</td>';
                html += '<td>' + clicks.toLocaleString() + '</td>';
                html += '<td>' + (sent > 0 ? ((opens  / sent) * 100).toFixed(1) + '%' : '—') + '</td>';
                html += '<td>' + (sent > 0 ? ((clicks / sent) * 100).toFixed(1) + '%' : '—') + '</td>';
                html += '</tr>';
            });

            html += '</tbody></table>';
            $c.html(html);
        },

        renderLifecycleData: function(lifecycleData) {
            var $c = $('#lifecycle-analysis-container');
            if (!lifecycleData || !lifecycleData.length) {
                $c.html('<p>No lifecycle data available.</p>');
                return;
            }

            var html = '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                '<th>Time Subscribed</th><th>Subscribers</th><th>Avg Engagement Score</th><th>Total Events</th>' +
                '</tr></thead><tbody>';

            lifecycleData.forEach(function(row) {
                var months = Math.floor((row.days_subscribed || 0) / 30);
                var label  = months === 0 ? '< 1 month' : (months === 1 ? '1 month' : months + ' months');
                html += '<tr>';
                html += '<td>' + label + '</td>';
                html += '<td>' + parseInt(row.subscriber_count || 0).toLocaleString() + '</td>';
                html += '<td>' + parseFloat(row.avg_engagement || 0).toFixed(1) + '</td>';
                html += '<td>' + parseInt(row.total_events || 0).toLocaleString() + '</td>';
                html += '</tr>';
            });

            html += '</tbody></table>';
            $c.html(html);
        }
    };

})(jQuery);