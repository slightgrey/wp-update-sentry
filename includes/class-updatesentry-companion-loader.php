<?php
/**
 * Collects the plugin's actions and filters and registers them with WordPress.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Hook registry: components queue their hooks here, `run()` registers them all.
 */
class UpdateSentry_Companion_Loader {

	/**
	 * Queued actions.
	 *
	 * @var array<int, array{hook: string, component: object, callback: string, priority: int, accepted_args: int}>
	 */
	protected array $actions = array();

	/**
	 * Queued filters.
	 *
	 * @var array<int, array{hook: string, component: object, callback: string, priority: int, accepted_args: int}>
	 */
	protected array $filters = array();

	/**
	 * Queues an action.
	 *
	 * @param string $hook          WordPress action name.
	 * @param object $component     Object that owns the callback.
	 * @param string $callback      Method name on the component.
	 * @param int    $priority      Hook priority.
	 * @param int    $accepted_args Number of arguments the callback accepts.
	 *
	 * @return void
	 */
	public function add_action( string $hook, object $component, string $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$this->actions[] = $this->entry( $hook, $component, $callback, $priority, $accepted_args );
	}

	/**
	 * Queues a filter.
	 *
	 * @param string $hook          WordPress filter name.
	 * @param object $component     Object that owns the callback.
	 * @param string $callback      Method name on the component.
	 * @param int    $priority      Hook priority.
	 * @param int    $accepted_args Number of arguments the callback accepts.
	 *
	 * @return void
	 */
	public function add_filter( string $hook, object $component, string $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$this->filters[] = $this->entry( $hook, $component, $callback, $priority, $accepted_args );
	}

	/**
	 * Registers every queued action and filter with WordPress.
	 *
	 * @return void
	 */
	public function run(): void {
		foreach ( $this->filters as $filter ) {
			add_filter( $filter['hook'], array( $filter['component'], $filter['callback'] ), $filter['priority'], $filter['accepted_args'] );
		}

		foreach ( $this->actions as $action ) {
			add_action( $action['hook'], array( $action['component'], $action['callback'] ), $action['priority'], $action['accepted_args'] );
		}
	}

	/**
	 * Builds one queue entry.
	 *
	 * @param string $hook          Hook name.
	 * @param object $component     Object that owns the callback.
	 * @param string $callback      Method name on the component.
	 * @param int    $priority      Hook priority.
	 * @param int    $accepted_args Number of arguments the callback accepts.
	 *
	 * @return array{hook: string, component: object, callback: string, priority: int, accepted_args: int} The entry.
	 */
	private function entry( string $hook, object $component, string $callback, int $priority, int $accepted_args ): array {
		return array(
			'hook'          => $hook,
			'component'     => $component,
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
		);
	}
}
